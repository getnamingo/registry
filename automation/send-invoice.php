<?php

/*
 * Namingo Registry
 *
 * Copyright (c) 2023-2026 Association NAMINGO
 * Copyright (c) 2025-2026 Namingo contributors
 *
 * Originally developed by Taras Kondratyuk,
 * with contributions from Terbora Ltd.
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

require __DIR__ . '/vendor/autoload.php';

$c = require_once 'config.php';
require_once 'helpers.php';

// Connect to the database
$dsn = "{$c['db_type']}:host={$c['db_host']};dbname={$c['db_database']};port={$c['db_port']}";
$logFilePath = '/var/log/namingo/send_invoice.log';
$log = setupLogger($logFilePath, 'Invoice_Generator');
$log->info('job started.');

try {
    $pdo = new PDO($dsn, $c['db_username'], $c['db_password']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    $log->error('DB Connection failed: ' . $e->getMessage());
    exit(1);
}

$settingsStmt = $pdo->query("
    SELECT name, value FROM settings
    WHERE name IN ('email', 'phone', 'company_name')
");
$settings = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);

$supportEmail = $settings['email'] ?? 'default-support@example.com';
$supportPhoneNumber = $settings['phone'] ?? '+1.23456789';
$registryName = $settings['company_name'] ?? 'Example Registry LLC';

$previous = date("Y-m", strtotime("first day of previous month"));

try {
    // Fetch registrars and their contact IDs where type is 'billing'
    $stmt = $pdo->prepare("
        SELECT r.id, r.name, rc.id AS billing_contact_id, rc.org as registrar_name, rc.email AS billing_email
        FROM registrar r
        LEFT JOIN registrar_contact rc ON r.id = rc.registrar_id AND rc.type = 'billing'
    ");
    $stmt->execute();
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($result as $row) {
        if (empty($row['billing_contact_id'])) {
            $log->warning("Missing billing contact for registrar ID {$row['id']}, skipping invoice.");
            continue;
        }

        $startDate = $previous . "-01";
        $endDate = date("Y-m-d", strtotime("+1 month", strtotime($startDate)));
        $combinedStmt = $pdo->prepare("
            SELECT 
                COUNT(id) AS trans, 
                SUM(CASE WHEN domain_name <> 'deposit' THEN amount ELSE 0 END) AS total 
            FROM 
                statement 
            WHERE 
                registrar_id = :registrarId AND 
                date >= :startDate AND date < :endDate
        ");
        $combinedStmt->bindParam(':registrarId', $row['id'], PDO::PARAM_INT);
        $combinedStmt->bindParam(':startDate', $startDate);
        $combinedStmt->bindParam(':endDate', $endDate);
        $combinedStmt->execute();
        $combinedResult = $combinedStmt->fetch(PDO::FETCH_ASSOC);

        $refundAggregate = $c['db_type'] === 'pgsql' ? "STRING_AGG(description, E'\\n')" : "GROUP_CONCAT(description SEPARATOR '\\n')";
        $refundStmt = $pdo->prepare("
            SELECT  $refundAggregate AS refund_list,
                    SUM(amount)                        AS refund_total
            FROM    payment_history
            WHERE   registrar_id = :registrarId
              AND   date >= :startDate AND date < :endDate
              AND   description LIKE '%provides a credit%'
        ");
        $refundStmt->bindParam(':registrarId', $row['id'], PDO::PARAM_INT);
        $refundStmt->bindParam(':startDate', $startDate);
        $refundStmt->bindParam(':endDate', $endDate);
        $refundStmt->execute();
        $refundRow        = $refundStmt->fetch(PDO::FETCH_ASSOC);
        $refundTotal      = $refundRow['refund_total'] ?? 0;
        $refundDetailsRaw = $refundRow['refund_list']  ?? '';

        $transactionsCount = $combinedResult['trans'] ?? 0;
        $totalAmount       = ($combinedResult['total'] ?? 0) - $refundTotal;

        if ($transactionsCount > 0 && $totalAmount > 0) {
            try {
                $pdo->beginTransaction();

                // Serialize invoice generation for this registrar. The email
                // is deliberately sent after the database transaction commits.
                $lockStmt = $pdo->prepare('SELECT id FROM registrar WHERE id = ? FOR UPDATE');
                $lockStmt->execute([$row['id']]);
                if ($lockStmt->fetchColumn() === false) {
                    throw new RuntimeException("Registrar {$row['id']} does not exist");
                }
                $lockStmt->closeCursor();

                $currentDateTime = new DateTimeImmutable();
                $invoiceWindowStart = $currentDateTime
                    ->modify('first day of this month')
                    ->setTime(0, 0)
                    ->format('Y-m-d H:i:s.v');
                $invoiceWindowEnd = $currentDateTime
                    ->modify('first day of next month')
                    ->setTime(0, 0)
                    ->format('Y-m-d H:i:s.v');
                $existingInvoiceStmt = $pdo->prepare(
                    'SELECT id FROM invoices
                     WHERE registrar_id = ? AND issue_date >= ? AND issue_date < ?
                     LIMIT 1'
                );
                $existingInvoiceStmt->execute([
                    $row['id'],
                    $invoiceWindowStart,
                    $invoiceWindowEnd,
                ]);
                $existingInvoiceId = $existingInvoiceStmt->fetchColumn();
                $existingInvoiceStmt->closeCursor();
                if ($existingInvoiceId !== false) {
                    $pdo->commit();
                    $log->info("Invoice already exists for registrar {$row['id']} this month; skipping duplicate generation.");
                    continue;
                }

                // Reconstruct closing cash from the locked balance and subsequent ledger entries.
                $balanceStmt = $pdo->prepare(
                    'SELECT r.currency, r.accountBalance - COALESCE((
                         SELECT SUM(amount) FROM payment_history
                         WHERE registrar_id = r.id AND date >= ?
                     ), 0) AS closing_balance
                     FROM registrar r WHERE r.id = ?'
                );
                $balanceStmt->execute([$endDate, $row['id']]);
                $account = $balanceStmt->fetch(PDO::FETCH_ASSOC);
                $paid = $account['closing_balance'] >= 0;
                $paymentStatus = $paid ? 'paid' : 'unpaid';
                $dueDate = $paid ? null : $currentDateTime->modify('+30 days');
                $notes = $paid
                    ? "Your account balance covered the charges for $previous."
                    : sprintf('Your account was short by %s %s at the end of %s. Check your current balance before making a deposit.',
                        $account['currency'], number_format(-$account['closing_balance'], 2, '.', ''), $previous);

                $insertStmt = $pdo->prepare("INSERT INTO invoices (registrar_id, billing_contact_id, issue_date, due_date, total_amount, payment_status, notes, created_at) VALUES (:registrarId, :billingContactId, :issueDate, :dueDate, :totalAmount, :paymentStatus, :notes, :createdAt)");

                $currentDateTimeMilliseconds = $currentDateTime->format('Y-m-d H:i:s.v');
                $insertStmt->bindParam(':registrarId', $row['id'], PDO::PARAM_INT);
                $insertStmt->bindParam(':billingContactId', $row['billing_contact_id'], PDO::PARAM_INT);
                $insertStmt->bindParam(':issueDate', $currentDateTimeMilliseconds);
                $insertStmt->bindValue(':dueDate', $dueDate?->format('Y-m-d H:i:s.v'), $paid ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $insertStmt->bindParam(':totalAmount', $totalAmount, PDO::PARAM_STR);
                $insertStmt->bindParam(':paymentStatus', $paymentStatus);
                $insertStmt->bindValue(':notes', $notes);
                $insertStmt->bindParam(':createdAt', $currentDateTimeMilliseconds);
                $insertStmt->execute();

                $invoiceNumber = $pdo->lastInsertId($c['db_type'] === 'pgsql' ? 'invoices_id_seq' : null);
                $currentDateFormatted = date("Ymd");
                $invoiceIdFormatted = "I" . $invoiceNumber . "-" . $currentDateFormatted;

                $updateQuery = "UPDATE invoices SET invoice_number = :invoiceIdFormatted WHERE id = :invoiceNumber";
                $stmt = $pdo->prepare($updateQuery);
                $stmt->bindParam(':invoiceIdFormatted', $invoiceIdFormatted, PDO::PARAM_STR);
                $stmt->bindParam(':invoiceNumber', $invoiceNumber, PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException("Failed to assign invoice number for invoice $invoiceNumber");
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $log->error("Failed to generate invoice for registrar {$row['id']}: " . $e->getMessage());
                continue;
            }

            $log->info("Generated invoice {$invoiceIdFormatted} for registrar ID {$row['id']} ({$row['registrar_name']}) - Amount: {$totalAmount}");

            $issueDate = $currentDateTime->format('Y-m-d');

            if (empty($row['billing_email'])) {
                $log->warning("Missing billing email for registrar ID {$row['id']}, skipping email.");
                continue;
            }

            // Prepare the email content
            $subject = "New Invoice Notification - " . $issueDate;
            $creditsSection = '';

            if ($refundTotal > 0) {
                $escapedRefundTotal = htmlspecialchars(
                    (string)$refundTotal,
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );
                $escapedRefundDetails = nl2br(
                    htmlspecialchars(
                        (string)$refundDetailsRaw,
                        ENT_QUOTES | ENT_SUBSTITUTE,
                        'UTF-8'
                    ),
                    false
                );
                $creditsSection = sprintf(
                    '<div class="notice" style="margin:24px 0; padding:16px 18px; background-color:#f3f5f2; border-left:3px solid #70867d; border-radius:8px; color:#3f4743;">'
                    . '<p><strong>Credits This Period:</strong> -%s</p>'
                    . '<p class="muted" style="color:#737a75; font-size:14px;">(Details below)</p>'
                    . '<p style="word-break:break-word;">%s</p>'
                    . '</div>',
                    $escapedRefundTotal,
                    $escapedRefundDetails
                );
            }

            $body = renderEmailTemplate(
                'send-invoice.html',
                [
                    'registry_name' => $registryName,
                    'registrar_name' => $row['registrar_name'],
                    'issue_date' => $issueDate,
                    'invoice_number' => $invoiceIdFormatted,
                    'payment_status' => $paid ? 'Paid' : 'Unpaid, due ' . $dueDate->format('Y-m-d'),
                    'payment_note' => $notes,
                    'total_amount' => $account['currency'] . ' ' . number_format($totalAmount, 2, '.', ''),
                    'credits_section' => $creditsSection,
                    'support_email' => $supportEmail,
                    'support_phone' => $supportPhoneNumber,
                ],
                ['credits_section']
            );

            // Prepare the data array for the cURL request
            $data = [
                'type' => 'sendmail', 
                'subject' => $subject,
                'body' => $body,
                'toEmail' => $row['billing_email'],
            ];
            
            $url = 'http://127.0.0.1:8250';

            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => 'POST',
                CURLOPT_POSTFIELDS     => json_encode($data),
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Content-Length: ' . strlen(json_encode($data)),
                    'Authorization: Bearer ' . $c['msg_api_token'],
                ],
            ];

            $curl = curl_init($url);
            curl_setopt_array($curl, $options);

            $response = curl_exec($curl);
            $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);

            if ($response === false) {
                $log->error('Email connection failed: ' . curl_error($curl));
            } elseif ($httpCode !== 202) {
                $log->error("Email producer rejected invoice notification. HTTP $httpCode");
            } else {
                $log->info("Invoice notification queued for registrar {$row['id']}.");
            }
        }
    }
    $log->info('job finished successfully.');
} catch (PDOException $e) {
    $log->error('Database error: ' . $e->getMessage());
} catch (Throwable $e) {
    $log->error('Error: ' . $e->getMessage());
}