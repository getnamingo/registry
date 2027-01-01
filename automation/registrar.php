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

$c = require_once 'config.php';
require_once 'helpers.php';

// Connect to the database
$dsn = "{$c['db_type']}:host={$c['db_host']};dbname={$c['db_database']};port={$c['db_port']}";
$logFilePath = '/var/log/namingo/registrar.log';
$log = setupLogger($logFilePath, 'Registrar_Maintenance');
$log->info('job started.');

try {
    $pdo = new PDO($dsn, $c['db_username'], $c['db_password']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    $log->error('DB Connection failed: ' . $e->getMessage());
    exit(1);
}

if (filter_var($c['cron_accounting'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    try {
        $legacyMaxId = $pdo->query("SELECT value FROM settings WHERE name = 'legacy_invoice_max_id'")->fetchColumn();
        if (!ctype_digit((string) $legacyMaxId)) {
            throw new RuntimeException('Missing or invalid legacy_invoice_max_id');
        }

        $pending = $pdo->prepare("SELECT i.id FROM invoices i JOIN registrar r ON r.id = i.registrar_id
            WHERE i.id > ? AND i.payment_status IN ('unpaid', 'overdue') AND r.accountBalance >= 0");
        $pending->execute([$legacyMaxId]);

        // Recheck the cash balance under lock. Charges have already been debited.
        $settle = $pdo->prepare("UPDATE invoices SET payment_status = 'paid', updated_at = CURRENT_TIMESTAMP
            WHERE id = ? AND payment_status IN ('unpaid', 'overdue')
              AND EXISTS (SELECT 1 FROM registrar WHERE id = invoices.registrar_id AND accountBalance >= 0 FOR UPDATE)");
        foreach ($pending->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $settle->execute([$id]);
            if ($settle->rowCount() === 1) {
                $log->info("Automatically marked invoice ID $id as paid.");
            }
        }
    } catch (Throwable $e) {
        $log->error('Invoice settlement failed: ' . $e->getMessage());
    }
}

$stmt = $pdo->prepare("SELECT value FROM settings WHERE name = :name");
$stmt->execute(['name' => 'email']);
$row = $stmt->fetch();
if ($row) {
    $supportEmail = $row['value'];
} else {
    $supportEmail = 'default-support@example.com';
}

$stmt = $pdo->prepare("SELECT value FROM settings WHERE name = :name");
$stmt->execute(['name' => 'phone']);
$row = $stmt->fetch();
if ($row) {
    $supportPhoneNumber = $row['value'];
} else {
    $supportPhoneNumber = '+1.23456789';
}

$stmt = $pdo->prepare("SELECT value FROM settings WHERE name = :name");
$stmt->execute(['name' => 'company_name']);
$row = $stmt->fetch();
if ($row) {
    $registryName = $row['value'];
} else {
    $registryName = 'Example Registry LLC';
}

// Define the query
$sql = 'SELECT id, clid, name, accountBalance AS "accountBalance",
        creditThreshold AS "creditThreshold", thresholdType AS "thresholdType",
        creditLimit AS "creditLimit", email, currency
        FROM registrar';

try {
    $redis = new Redis();
    if (!$redis->connect('127.0.0.1', 6379, 1.0)) {
        throw new RuntimeException('Failed to connect to Redis');
    }
    $stmt = $pdo->query($sql);

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $balance = (float)$row['accountBalance'];
        $creditLimit = (float)$row['creditLimit'];
        $threshold = $row['thresholdType'] === 'percent'
            ? round($creditLimit * (float)$row['creditThreshold'] / 100, 2)
            : (float)$row['creditThreshold'];
        $row['notificationThreshold'] = number_format($threshold, 2, '.', '');

        if (($balance + $creditLimit) < 0) {
            $case = 'over_limit';
        } elseif ($balance == 0) {
            $case = 'zero_balance';
        } elseif ($balance <= $threshold) {
            $case = 'low_balance';
        } else {
            continue;
        }

        // Reserve briefly during queueing. A different alert type can still be sent immediately.
        $key = "registrar-alert:{$c['db_database']}:{$row['id']}:$case";
        if (!$redis->set($key, 1, ['nx', 'ex' => 300])) {
            continue;
        }
        if (sendEmail($row, $case, $log, $supportEmail, $supportPhoneNumber, $registryName)) {
            $redis->expire($key, 86400);
        }
    }

    $log->info('job finished successfully.');
} catch (PDOException $e) {
    $log->error('Database error: ' . $e->getMessage());
} catch (Throwable $e) {
    $log->error('Error: ' . $e->getMessage());
}

// Function to send email
function sendEmail($data, $case, $log, $supportEmail, $supportPhoneNumber, $registryName): bool {
    global $c;

    switch ($case) {
        case 'low_balance':
            $subject = "Low balance alert for registrar: " . $data['clid'];
            $alertTitle = 'Low Balance Alert';
            $alertMessage = "We are writing to inform you that your account with us currently has a low balance. As of now, your account balance is {$data['currency']} {$data['accountBalance']}, which is at or below the credit threshold of {$data['currency']} {$data['notificationThreshold']}.";
            break;

        case 'zero_balance':
            $subject = "Zero balance alert for registrar: " . $data['clid'];
            $alertTitle = 'Zero Balance Alert';
            $alertMessage = 'We have noticed that your account balance with us is currently zero. Please top up your account to avoid potential service interruptions.';
            break;

        case 'over_limit':
            $subject = "Over limit alert for registrar: " . $data['clid'];
            $alertTitle = 'Credit Limit Alert';
            $alertMessage = 'Your account is currently past the credit limit. Immediate action is required to bring your account back into good standing and avoid service disruption.';
            break;

        default:
            $subject = "Alert for registrar: " . $data['clid'];
            $alertTitle = 'Account Alert';
            $alertMessage = "This is a generic warning for registrar: {$data['clid']}.";
    }

    $message = renderEmailTemplate(
        'registrar.html',
        [
            'registry_name' => $registryName,
            'registrar_name' => $data['name'],
            'registrar_id' => $data['clid'],
            'alert_title' => $alertTitle,
            'alert_message' => $alertMessage,
            'support_email' => $supportEmail,
            'support_phone' => $supportPhoneNumber,
        ]
    );

    $toSend = [
        'type'    => 'sendmail',
        'subject' => $subject,
        'body'    => $message,
        'toEmail' => $data['email'],
    ];

    try {
        $payload = json_encode(
            $toSend,
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );
    } catch (JsonException $e) {
        $log->error('Unable to encode email payload', [
            'clid' => $data['clid'],
            'error' => $e->getMessage(),
        ]);
        return false;
    }

    $url = 'http://127.0.0.1:8250';

    $headers = [
        'Content-Type: application/json',
        'Content-Length: ' . strlen($payload),
    ];

    $apiToken = (string)($c['msg_api_token'] ?? '');

    if ($apiToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiToken;
    }

    $curl = curl_init($url);

    if ($curl === false) {
        $log->error('Unable to initialize cURL', [
            'clid' => $data['clid'],
        ]);
        return false;
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($curl);
    $curlError = curl_error($curl);
    $curlErrno = curl_errno($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    if ($response === false) {
        $log->error('Message producer connection failed', [
            'clid' => $data['clid'],
            'error' => $curlError,
            'errno' => $curlErrno,
        ]);
        return false;
    }

    if ($httpCode !== 202) {
        $log->error('Message producer rejected email', [
            'clid' => $data['clid'],
            'http_code' => $httpCode,
            'response' => substr((string)$response, 0, 500),
        ]);
        return false;
    }

    $result = json_decode($response, true);

    $log->info('Email queued successfully', [
        'clid' => $data['clid'],
        'message_id' => $result['id'] ?? null,
    ]);
    return true;
}
