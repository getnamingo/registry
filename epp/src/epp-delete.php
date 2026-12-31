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

function processContactDelete($conn, $db, $xml, $clid, $database_type, $trans) {
    $contactID = (string) $xml->command->delete->children('urn:ietf:params:xml:ns:contact-1.0')->delete->{'id'};
    $clTRID = (string) $xml->command->clTRID;

    if (!$contactID) {
        sendEppError($conn, $db, 2003, 'Missing contact:id', $clTRID, $trans);
        return;
    }

    $invalid_identifier = validate_identifier($contactID);
    if ($invalid_identifier) {
        sendEppError($conn, $db, 2005, 'Invalid contact:id', $clTRID, $trans);
        return;
    }

    $stmt = $db->prepare("SELECT id, clid FROM contact WHERE identifier = ? LIMIT 1");
    $stmt->execute([$contactID]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    $contact_id = $row['id'] ?? null;
    $registrar_id_contact = $row['clid'] ?? null;

    if (!$contact_id) {
        sendEppError($conn, $db, 2303, 'contact:id does not exist', $clTRID, $trans);
        return;
    }
    
    $clid = getClid($db, $clid);
    if ($clid !== $registrar_id_contact) {
        sendEppError($conn, $db, 2201, 'Contact belongs to another registrar', $clTRID, $trans);
        return;
    }

    $stmt = $db->prepare("SELECT id FROM domain WHERE registrant = ? LIMIT 1");
    $stmt->execute([$contact_id]);
    $registrantExists = $stmt->fetchColumn();
    $stmt->closeCursor();

    if ($registrantExists) {
        sendEppError($conn, $db, 2305, 'This contact is associated with a domain as a registrant', $clTRID, $trans);
        return;
    }

    $stmt = $db->prepare("SELECT id FROM domain_contact_map WHERE contact_id = ? LIMIT 1");
    $stmt->execute([$contact_id]);
    $contactInUse = $stmt->fetchColumn();
    $stmt->closeCursor();

    if ($contactInUse) {
        sendEppError($conn, $db, 2305, 'This contact is associated with a domain', $clTRID, $trans);
        return;
    }

    $stmt = $db->prepare("SELECT status FROM contact_status WHERE contact_id = ?");
    $stmt->execute([$contact_id]);
    $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt->closeCursor();

    foreach ($statuses as $status) {
        if (preg_match('/(UpdateProhibited|DeleteProhibited)$/', $status) || preg_match('/^pending/', $status)) {
            sendEppError($conn, $db, 2304, 'It has a status that does not allow deletion', $clTRID, $trans);
            return;
        }
    }

    try {
        $db->beginTransaction();

        $db->prepare("DELETE FROM contact_postalInfo WHERE contact_id = ?")->execute([$contact_id]);
        $db->prepare("DELETE FROM contact_authInfo WHERE contact_id = ?")->execute([$contact_id]);
        $db->prepare("DELETE FROM contact_status WHERE contact_id = ?")->execute([$contact_id]);

        $stmt = $db->prepare("DELETE FROM contact WHERE id = ?");
        $stmt->execute([$contact_id]);

        if ($stmt->rowCount() !== 1) {
            $db->rollBack();
            sendEppError($conn, $db, 2400, 'Contact was not deleted, it probably has links to other objects', $clTRID, $trans);
            return;
        }

        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        sendEppError($conn, $db, 2400, 'Contact was not deleted due to a database error', $clTRID, $trans);
        return;
    }

    $svTRID = generateSvTRID();
    $response = [
        'command' => 'delete_contact',
        'resultCode' => 1000,
        'lang' => 'en-US',
        'message' => 'Command completed successfully',
        'clTRID' => $clTRID,
        'svTRID' => $svTRID,
    ];

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    updateTransaction($db, 'delete', 'contact', $contactID, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}

function processHostDelete($conn, $db, $xml, $clid, $database_type, $trans, bool $protectSubordinateHosts = false) {
    $hostName = $xml->command->delete->children('urn:ietf:params:xml:ns:host-1.0')->delete->name;
    $clTRID = (string) $xml->command->clTRID;

    if (!$hostName) {
        sendEppError($conn, $db, 2003, 'Specify your host name', $clTRID, $trans);
        return;
    }

    $hostName = strtolower((string)$hostName);

    // Validation for host name
    if (!validateHostName($hostName, allowLegacy: true)) {
        sendEppError($conn, $db, 2005, 'Invalid host name', $clTRID, $trans);
        return;
    }

    $query = "SELECT id, clid FROM host WHERE name = :name LIMIT 1";
    $stmt = $db->prepare($query);
    $stmt->execute([':name' => $hostName]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    $host_id = $result['id'] ?? null;
    $registrar_id_host = $result['clid'] ?? null;

    if (!$host_id) {
        sendEppError($conn, $db, 2303, 'host:name does not exist', $clTRID, $trans);
        return;
    }
    
    $clid = getClid($db, $clid);
    if ($clid !== $registrar_id_host) {
        sendEppError($conn, $db, 2201, 'Host belongs to another registrar', $clTRID, $trans);
        return;
    }

    if ($protectSubordinateHosts && hasLockedHostParent($db, [$hostName])) {
        sendEppError($conn, $db, 2304, 'Host changes are prohibited by the parent domain', $clTRID, $trans);
        return;
    }

    $query = "SELECT domain_id FROM domain_host_map WHERE host_id = :host_id LIMIT 1";
    $stmt = $db->prepare($query);
    $stmt->execute([':host_id' => $host_id]);
    $nameserver_inuse = $stmt->fetchColumn();
    $stmt->closeCursor();

    if ($nameserver_inuse) {
        sendEppError($conn, $db, 2305, 'It is not possible to delete because it is a dependency, it is used by some domain', $clTRID, $trans);
        return;
    }

    $query = "SELECT status FROM host_status WHERE host_id = :host_id";
    $stmt = $db->prepare($query);
    $stmt->execute([':host_id' => $host_id]);
    $statuses = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt->closeCursor();

    foreach ($statuses as $status) {
        if (preg_match('/(UpdateProhibited|DeleteProhibited)$/', $status) || preg_match('/^pending/', $status)) {
            sendEppError($conn, $db, 2304, 'The host has a status that does not allow deletion', $clTRID, $trans);
            return;
        }
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("DELETE FROM host_addr WHERE host_id = :host_id");
        $stmt->execute([':host_id' => $host_id]);

        $stmt = $db->prepare("DELETE FROM host_status WHERE host_id = :host_id");
        $stmt->execute([':host_id' => $host_id]);

        $stmt = $db->prepare("DELETE FROM host WHERE id = :host_id");
        $stmt->execute([':host_id' => $host_id]);

        if ($stmt->rowCount() !== 1) {
            $db->rollBack();
            sendEppError($conn, $db, 2400, 'The host was not deleted, it depends on other objects', $clTRID, $trans);
            return;
        }

        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        sendEppError($conn, $db, 2400, 'The host was not deleted due to a database error', $clTRID, $trans);
        return;
    }

    $svTRID = generateSvTRID();
    $response = [
        'command' => 'delete_host',
        'resultCode' => 1000,
        'lang' => 'en-US',
        'message' => 'Command completed successfully',
        'clTRID' => $clTRID,
        'svTRID' => $svTRID,
    ];

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    updateTransaction($db, 'delete', 'host', $hostName, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}

function processDomainDelete($conn, $db, $xml, $clid, $database_type, $trans) {
    $domainName = $xml->command->delete->children('urn:ietf:params:xml:ns:domain-1.0')->delete->name;
    $clTRID = (string) $xml->command->clTRID;
    
    $extensionNode = $xml->command->extension;
    if (isset($extensionNode)) {
        $launch_delete = $xml->xpath('//launch:delete')[0] ?? null;
    }
    
    if (!$domainName) {
        sendEppError($conn, $db, 2003, 'Please specify the domain name that will be deleted', $clTRID, $trans);
        return;
    }

    $domainName = strtolower((string)$domainName);

    $invalid_domain = validate_label($domainName, $db);
    if ($invalid_domain) {
        sendEppError($conn, $db, 2306, 'Invalid domain:name', $clTRID, $trans);
        return;
    }

    if (isset($launch_delete)) {
        $phaseType = (string)$launch_delete->children('urn:ietf:params:xml:ns:launch-1.0')->phase;
        $applicationID = (string)$launch_delete->children('urn:ietf:params:xml:ns:launch-1.0')->applicationID;
        if ($phaseType === '' || $applicationID === '') {
            sendEppError($conn, $db, 2003, 'Missing launch phase or application ID', $clTRID, $trans);
            return;
        }
        $stmt = $db->prepare('SELECT id, clid, NULL AS rgpstatus FROM application WHERE name = :name AND phase_type = :phase AND application_id = :applicationID LIMIT 1');
    } else {
        $stmt = $db->prepare('SELECT id, clid, rgpstatus FROM domain WHERE name = :name LIMIT 1');
    }
    $stmt->execute(isset($launch_delete)
        ? [':name' => $domainName, ':phase' => $phaseType, ':applicationID' => $applicationID]
        : [':name' => $domainName]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    if (!$result) {
        sendEppError($conn, $db, 2303, 'domain:name does not exist', $clTRID, $trans);
        return;
    }

    $domain_id = $result['id'];
    $registrar_id_domain = $result['clid'];
    $rgpstatus = $result['rgpstatus'];

    $stmt = $db->prepare("SELECT id, currency FROM registrar WHERE clid = :clid LIMIT 1");
    $stmt->bindParam(':clid', $clid, PDO::PARAM_STR);
    $stmt->execute();
    $result2 = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    $clid = $result2['id'];
    $currency = $result2['currency'];

    if ($clid != $registrar_id_domain) {
        sendEppError($conn, $db, 2201, 'Domain belongs to another registrar', $clTRID, $trans);
        return;
    }

    if (isset($launch_delete)) {
        $phaseType = (string) $launch_delete->children('urn:ietf:params:xml:ns:launch-1.0')->phase;
        $applicationID = (string) $launch_delete->children('urn:ietf:params:xml:ns:launch-1.0')->applicationID;
        
        $stmt = $db->prepare("SELECT id FROM application WHERE name = ? AND phase_type = ? AND application_id = ? LIMIT 1");
        $stmt->execute([$domainName, $phaseType, $applicationID]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if (!$result) {
            sendEppError($conn, $db, 2306, "Please verify the launch phase and/or the application ID", $clTRID, $trans);
            return;
        }

        try {
            $db->beginTransaction();

            $stmt = $db->prepare("DELETE FROM application_contact_map WHERE domain_id = ?");
            $stmt->execute([$domain_id]);

            $stmt = $db->prepare("DELETE FROM application_host_map WHERE domain_id = ?");
            $stmt->execute([$domain_id]);

            $stmt = $db->prepare("DELETE FROM application_status WHERE domain_id = ?");
            $stmt->execute([$domain_id]);

            $stmt = $db->prepare("DELETE FROM application WHERE id = ?");
            $stmt->execute([$domain_id]);

            if ($stmt->rowCount() !== 1) {
                $db->rollBack();
                sendEppError($conn, $db, 2400, 'The application has not been deleted, it has something to do with other objects', $clTRID, $trans);
                return;
            }

            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            sendEppError($conn, $db, 2400, 'The application has not been deleted due to a database error', $clTRID, $trans);
            return;
        }

        $svTRID = generateSvTRID();
        $response = [
            'command' => 'delete_domain',
            'resultCode' => 1000,
            'lang' => 'en-US',
            'message' => 'Command completed successfully',
            'clTRID' => $clTRID,
            'svTRID' => $svTRID,
        ];

    } else {
        $grace_period = 30;
        
        try {
            $db->beginTransaction();

            $stmt = $db->prepare("SELECT crdate, exdate, trdate, rgpresTime AS restored, rgpstatus, CURRENT_TIMESTAMP(3) AS deleted_at FROM domain WHERE id = ? AND clid = ? FOR UPDATE");
            $stmt->execute([$domain_id, $clid]);
            $domain = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$domain || $domain['rgpstatus'] !== $rgpstatus) {
                $db->rollBack();
                sendEppError($conn, $db, 2304, 'Domain state changed before deletion', $clTRID, $trans);
                return;
            }

            $now = new \DateTimeImmutable($domain['deleted_at']);
            $isImmediateDeletion = $domain['rgpstatus'] === 'addPeriod' && $now < (new \DateTimeImmutable($domain['crdate']))->modify('+5 days');
            $stmt = $db->prepare("SELECT status FROM domain_status WHERE domain_id = ? FOR UPDATE");
            $stmt->execute([$domain_id]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $status) {
                if (preg_match('/(UpdateProhibited|DeleteProhibited)$|^pending/', $status)
                    || ($isImmediateDeletion && str_starts_with($status, 'server'))) {
                    $db->rollBack();
                    sendEppError($conn, $db, 2304, 'The domain name has a status that does not allow deletion', $clTRID, $trans);
                    return;
                }
            }

            $stmt = $db->prepare(
                "SELECT 1 FROM host h JOIN domain_host_map m ON m.host_id = h.id
                 WHERE h.domain_id = ? AND m.domain_id <> h.domain_id LIMIT 1 FOR UPDATE"
            );
            $stmt->execute([$domain_id]);
            if ($stmt->fetchColumn()) {
                $db->rollBack();
                sendEppError($conn, $db, 2305, 'A subordinate host is used by another domain', $clTRID, $trans);
                return;
            }

            $stmt = $db->prepare("DELETE FROM domain_status WHERE domain_id = ? AND status NOT LIKE 'server%'");
            $stmt->execute([$domain_id]);

            $deleteTime = (new DateTime("+$grace_period days"))->format('Y-m-d H:i:s.v');
            $stmt = $db->prepare("UPDATE domain SET rgpstatus = 'redemptionPeriod', delTime = ? WHERE id = ?");
            $stmt->execute([$deleteTime, $domain_id]);

            $stmt = $db->prepare("INSERT INTO domain_status (domain_id, status) VALUES(?, 'pendingDelete')");
            $stmt->execute([$domain_id]);

            // Only linked debits identify the registration, currency and original statement.
            $prefix = "$domain_id:$currency:";
            $since = max($now->modify('-45 days')->format('Y-m-d H:i:s.v'), $domain['trdate'], $domain['restored']);

            $stmt = $db->prepare(
                "SELECT p.gateway_reference, -p.amount AS credit, p.date, r.id AS refunded
                 FROM payment_history p
                 LEFT JOIN payment_history r ON r.gateway = 'grace_refund' AND r.gateway_reference = p.gateway_reference
                 WHERE p.gateway = 'domain_charge' AND p.gateway_reference LIKE ? AND p.registrar_id = ? AND p.date >= ?
                 ORDER BY p.id DESC"
            );
            $stmt->execute([$prefix . '%', $clid, $since]);
            $charges = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$charges && in_array($domain['rgpstatus'], ['addPeriod', 'renewPeriod', 'autoRenewPeriod', 'transferPeriod'], true)) {
                error_log("Review grace credit for domain ID $domain_id, registrar ID $clid. No linked charge found.");
            }

            $expiry = $domain['exdate'];
            $periodColumns = $database_type === 'pgsql' ? '"fromS", "toS"' : 'fromS, toS';
            $lookup = $db->prepare(
                "SELECT command, length_in_months, $periodColumns FROM statement
                 WHERE id = ? AND registrar_id = ? AND amount = ? AND LOWER(domain_name) = LOWER(?)"
            );
            foreach ($charges as $charge) {
                $reference = $charge['gateway_reference'];
                $lookup->execute([substr($reference, strlen($prefix)), $clid, $charge['credit'], $domainName]);
                $statement = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!$statement) {
                    throw new \RuntimeException('Domain charge does not match its statement');
                }

                $command = $statement['command'];
                $start = match ($command) {
                    'create' => $domain['crdate'],
                    'transfer' => $domain['trdate'],
                    'autoRenew' => $statement['fromS'],
                    'renew' => $charge['date'],
                    default => null,
                };
                $period = $command === 'autoRenew' ? '+45 days' : '+5 days';
                if ($start && !$charge['refunded'] && $charge['credit'] > 0
                    && $now < (new \DateTimeImmutable($start))->modify($period)) {
                    $description = "The registry provides a credit for the $command fee for domain $domainName during the grace period.";
                    $stmt = $db->prepare("UPDATE registrar SET accountBalance = accountBalance + ? WHERE id = ?");
                    $stmt->execute([$charge['credit'], $clid]);
                    $stmt = $db->prepare(
                        "INSERT INTO payment_history (registrar_id, date, description, amount, gateway, gateway_reference)
                         VALUES (?, CURRENT_TIMESTAMP(3), ?, ?, 'grace_refund', ?)"
                    );
                    $stmt->execute([$clid, $description, $charge['credit'], $reference]);

                    // Undo the exact term when possible and preserve any later, uncredited time.
                    $months = (int)$statement['length_in_months'];
                    if (!$isImmediateDeletion && $months > 0) {
                        $expiry = $expiry === $statement['toS']
                            ? $statement['fromS']
                            : (new \DateTimeImmutable($expiry))->modify("-$months months")->format('Y-m-d H:i:s.v');
                    }
                }
                // Even a free transfer ends the previous sponsor's refund eligibility.
                if ($command === 'transfer') {
                    break;
                }
            }

            if ($expiry !== $domain['exdate']) {
                $stmt = $db->prepare('UPDATE domain SET exdate = ? WHERE id = ?');
                $stmt->execute([$expiry, $domain_id]);
            }

            if ($isImmediateDeletion) {
                // Fetch host ids
                $stmt = $db->prepare("SELECT id FROM host WHERE domain_id = ?");
                $stmt->execute([$domain_id]);

                while ($host_id = $stmt->fetchColumn()) {
                    $db->exec("DELETE FROM host_addr WHERE host_id = $host_id");
                    $db->exec("DELETE FROM host_status WHERE host_id = $host_id");
                }
                $stmt->closeCursor();

                // Delete domain related records
                $db->exec("DELETE FROM domain_contact_map WHERE domain_id = $domain_id");
                $db->exec("DELETE FROM domain_host_map WHERE domain_id = $domain_id");
                $db->exec("DELETE FROM domain_authInfo WHERE domain_id = $domain_id");
                $db->exec("DELETE FROM domain_status WHERE domain_id = $domain_id");
                $db->exec("DELETE FROM secdns WHERE domain_id = $domain_id");
                $db->exec("DELETE FROM host WHERE domain_id = $domain_id");

                $stmt = $db->prepare("DELETE FROM domain WHERE id = ?");
                $stmt->execute([$domain_id]);

                if ($stmt->errorCode() != "00000") {
                    $db->rollBack();
                    sendEppError($conn, $db, 2400, 'The domain name has not been deleted, it has something to do with other objects', $clTRID, $trans);
                    return;
                }

                // Handle statistics
                $statisticsInsert = $database_type === 'pgsql'
                    ? 'INSERT INTO statistics (date) VALUES(CURRENT_DATE) ON CONFLICT (date) DO NOTHING'
                    : 'INSERT IGNORE INTO statistics (date) VALUES(CURRENT_DATE)';
                $db->exec($statisticsInsert);

                $db->exec("UPDATE statistics SET deleted_domains = deleted_domains + 1 WHERE date = CURRENT_DATE");
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            sendEppError($conn, $db, 2400, 'The domain name has not been deleted due to a database error', $clTRID, $trans);
            return;
        }
        
        $svTRID = generateSvTRID();
        $response = [
            'command' => 'delete_domain',
            'resultCode' => 1001,
            'lang' => 'en-US',
            'message' => 'Command completed successfully; action pending',
            'clTRID' => $clTRID,
            'svTRID' => $svTRID,
        ];
    }

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    updateTransaction($db, 'delete', 'domain', $domainName, $response['resultCode'], $response['message'], $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}
