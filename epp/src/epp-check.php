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

function processContactCheck($conn, $db, $xml, $trans) {
    $contactIDs = $xml->command->check->children('urn:ietf:params:xml:ns:contact-1.0')->check->{'id'};
    $clTRID = (string) $xml->command->clTRID;

    // Check if contactIDs is null or empty
    if ($contactIDs === null || count($contactIDs) == 0) {
        sendEppError($conn, $db, 2003, 'contact id', $clTRID, $trans);
        return;
    }

    if (count($contactIDs) > 10) {
        sendEppError($conn, $db, 2004, "Too many contact IDs in <check>, max 10", $clTRID, $trans);
        return;
    }

    $ids = [];

    foreach ($contactIDs as $contactID) {
        $contactID = (string)$contactID;

        $invalid_identifier = validate_identifier($contactID);
        if ($invalid_identifier) {
            sendEppError($conn, $db, 2005, $invalid_identifier, $clTRID, $trans);
            return;
        }

        $entry = [$contactID];

        $stmt = $db->prepare("SELECT 1 FROM contact WHERE identifier = :id");
        $stmt->execute(['id' => $contactID]);
        $available = $stmt->fetch() ? '0' : '1';
        $stmt->closeCursor();

        $entry[] = $available;
        if (!$available) {
            $entry[] = "In use";
        }

        $ids[] = $entry;
    }

    $svTRID = generateSvTRID();
    $response = [
        'command' => 'check_contact',
        'resultCode' => 1000,
        'lang' => 'en-US',
        'message' => 'Command completed successfully',
        'ids' => $ids,
        'clTRID' => $clTRID,
        'svTRID' => $svTRID,
    ];

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);

    if (is_array($ids)) {
        $ids = implode(',', array_column($ids, 0));
    }

    updateTransaction($db, 'check', 'contact', $ids, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}

function processHostCheck($conn, $db, $xml, $trans) {
    $hosts = $xml->command->check->children('urn:ietf:params:xml:ns:host-1.0')->check->{'name'};
    $clTRID = (string) $xml->command->clTRID;

    // Check if hosts is null or empty
    if ($hosts === null || count($hosts) == 0) {
        sendEppError($conn, $db, 2003, 'host name', $clTRID, $trans);
        return;
    }

    if (count($hosts) > 10) {
        sendEppError($conn, $db, 2004, "Too many hosts in <check>, max 10", $clTRID, $trans);
        return;
    }

    $results = [];
    foreach ($hosts as $host) {
        $host = (string)$host;

        if (
            strpos($host, '.') === false ||                         // No dot = not FQDN
            preg_match('/^\./', $host) ||                           // Starts with dot
            preg_match('/^-/', $host) ||                            // Starts with dash
            preg_match('/[^\w.-]/', $host)                          // Invalid characters
        ) {
            sendEppError($conn, $db, 2005, 'Host name must be fully qualified (FQDN)', $clTRID, $trans);
            return;
        }

        // Validation for host name
        if (!validateHostName($host)) {
            sendEppError($conn, $db, 2005, 'Invalid host name', $clTRID, $trans);
            return;
        }

        $stmt = $db->prepare("SELECT 1 FROM host WHERE name = :name");
        $stmt->execute(['name' => $host]);

        $results[$host] = $stmt->fetch() ? '0' : '1'; // 0 if exists, 1 if not
        $stmt->closeCursor();
    }

    $names = [];
    foreach ($results as $id => $available) {
        $entry = [$id, $available];
        // Check if the host is unavailable
        if (!$available) {
            $entry[] = "In use";
        }
        $names[] = $entry;
    }

    $svTRID = generateSvTRID();
    $response = [
        'command' => 'check_host',
        'resultCode' => 1000,
        'lang' => 'en-US',
        'message' => 'Command completed successfully',
        'names' => $names,
        'clTRID' => $clTRID,
        'svTRID' => $svTRID,
    ];

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    if (is_array($names)) {
        $names = implode(',', array_column($names, 0));
    }
    updateTransaction($db, 'check', 'host', $names, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}

function processDomainCheck($conn, $db, $xml, $trans, $clid) {
    $domains = $xml->command->check->children('urn:ietf:params:xml:ns:domain-1.0')->check->name;
    $clTRID = (string) $xml->command->clTRID;
    $launch_check = null;
    $fee_check = null;
    $allocation_token = null;

    // Check if domains is null or empty
    if ($domains === null || count($domains) == 0) {
        sendEppError($conn, $db, 2003, 'domain name', $clTRID, $trans);
        return;
    }

    if (count($domains) > 10) {
        sendEppError($conn, $db, 2004, "Too many domains in <check>, max 10", $clTRID, $trans);
        return;
    }

    foreach ($domains as $domain) {
        $domainName = (string) $domain;
        $invalid_label = validate_label($domainName, $db);
        if ($invalid_label) {
            sendEppError($conn, $db, 2005, ucfirst($invalid_label), $clTRID, $trans);
            return;
        }
    }

    $extensionNode = $xml->command->extension ?? null;
    if ($extensionNode !== null) {
        $tmp = $xml->xpath('//launch:check');
        $launch_check = $tmp[0] ?? null;

        $tmp = $xml->xpath('//fee:check');
        $fee_check = $tmp[0] ?? null;
    }
    $fees = [];
    $feeCurrency = null;
    if ($fee_check !== null) {
        if ($launch_check !== null) {
            sendEppError($conn, $db, 2102, 'Combined fee and launch checks are not supported', $clTRID, $trans);
            return;
        }
        $registrarId = getClid($db, $clid);
        $stmt = $db->prepare('SELECT currency FROM registrar WHERE id = ? LIMIT 1');
        $stmt->execute([$registrarId]);
        $feeCurrency = (string)$stmt->fetchColumn();
        $stmt->closeCursor();
        $requestedCurrency = (string)$fee_check->children('urn:ietf:params:xml:ns:epp:fee-1.0')->currency;
        if ($requestedCurrency !== '' && $requestedCurrency !== $feeCurrency) {
            sendEppError($conn, $db, 2004, 'Fee currency does not match registrar currency', $clTRID, $trans);
            return;
        }
        if (count($fee_check->children('urn:ietf:params:xml:ns:epp:fee-1.0')->command) === 0) {
            sendEppError($conn, $db, 2003, 'Missing fee:command', $clTRID, $trans);
            return;
        }
    }

    try {
        $allocation_token = allocationTokenParse($xml, 'check');
    } catch (InvalidArgumentException $e) {
        sendEppError($conn, $db, 2005, $e->getMessage(), $clTRID, $trans);
        return;
    }
    if ($allocation_token !== null && $launch_check !== null) {
        sendEppError($conn, $db, 2102, 'Allocation token and launch check cannot be combined', $clTRID, $trans);
        return;
    }

    if (isset($launch_check)) {
        $tmp = $xml->xpath('//launch:check/@type');
        $launchCheckType = isset($tmp[0]) ? (string)$tmp[0] : 'claims';

        $tmp = $xml->xpath('//launch:phase');
        $launchPhaseText = isset($tmp[0]) ? (string)$tmp[0] : '';
        $launchPhaseName = (string)($xml->xpath('//launch:phase/@name')[0] ?? '');
        if ($launchCheckType === 'claims' && $launchPhaseText === '') {
            sendEppError($conn, $db, 2003, 'Missing launch:phase', $clTRID, $trans);
            return;
        }

        if ($launchCheckType === 'claims' || $launchCheckType === 'trademark') {
            // Check if the domain has claims
            $names = [];
            foreach ($domains as $domain) {
                $domainName = (string) $domain;
                
                // Initialize a new domain entry with the domain name
                $domainEntry = [$domainName];
            
                $parts = extractDomainAndTLD($domainName);
                $label = $parts['domain'];
                
                $stmt = $db->prepare("SELECT claim_key FROM tmch_claims WHERE domain_label = :domainName LIMIT 1");
                $stmt->bindParam(':domainName', $label, PDO::PARAM_STR);
                $stmt->execute();
                $claim_key = $stmt->fetchColumn();
                $stmt->closeCursor();
                
                if ($claim_key) {
                    $domainEntry[] = 1;
                    $domainEntry[] = $claim_key;
                } else {
                    $domainEntry[] = 0;
                }

                // Append this domain entry to names
                $names[] = $domainEntry;
            }
            
            $svTRID = generateSvTRID();
            $response = [
                'command' => 'check_domain',
                'resultCode' => 1000,
                'lang' => 'en-US',
                'message' => 'Command completed successfully',
                'names' => $names,
                'launchCheck' => 1,
                'launchCheckType' => $launchCheckType,
                'launchPhase' => $launchPhaseText,
                'launchPhaseName' => $launchPhaseName,
                'clTRID' => $clTRID,
                'svTRID' => $svTRID,
            ];
        } else if ($launchCheckType === 'avail') {
            if ($launchPhaseText !== 'custom') {
                sendEppError($conn, $db, 2307, 'Unsupported launch availability phase', $clTRID, $trans);
                return;
            }
            if ($launchPhaseText === 'custom') {
                $launchPhaseName = (string) $xml->xpath('//launch:phase/@name')[0];
                
                if (!preg_match('/^[a-zA-Z0-9_-]+$/', $launchPhaseName)) {
                    sendEppError($conn, $db, 2005, 'Error in launch phase name', $clTRID, $trans);
                    return;
                }
                
                $names = [];
                foreach ($domains as $domain) {
                    $domainName = (string) $domain;

                    // Check if the domain is already taken
                    $stmt = $db->prepare("SELECT name FROM domain WHERE name = :domainName AND phase_name = :phase");
                    $stmt->bindParam(':domainName', $domainName, PDO::PARAM_STR);
                    $stmt->bindParam(':phase', $launchPhaseName, PDO::PARAM_STR);
                    $stmt->execute();
                    $taken = $stmt->fetchColumn();
                    $stmt->closeCursor();
                    $availability = $taken ? '0' : '1';

                    // Initialize a new domain entry with the domain name
                    $domainEntry = [$domainName];
                    
                    if ($availability === '0') {
                        // Domain is taken
                        $domainEntry[] = 0; // Set status to unavailable
                        $domainEntry[] = 'In use';
                    } else {
                        // Check if the domain is reserved
                        $parts = extractDomainAndTLD($domainName);
                        $label = $parts['domain'];

                        $stmt = $db->prepare("SELECT type FROM reserved_domain_names WHERE name = :domainName LIMIT 1");
                        $stmt->bindParam(':domainName', $label, PDO::PARAM_STR);
                        $stmt->execute();
                        $reserved = $stmt->fetchColumn();
                        $stmt->closeCursor();

                        if ($reserved) {
                            $domainEntry[] = 0; // Set status to unavailable
                            $domainEntry[] = ucfirst($reserved); // Capitalize the first letter
                        } else {
                            $domainEntry[] = 1; // Domain is available
                        }
                    }

                    // Append this domain entry to names
                    $names[] = $domainEntry;
                }
                
                $svTRID = generateSvTRID();
                $response = [
                    'command' => 'check_domain',
                    'resultCode' => 1000,
                    'lang' => 'en-US',
                    'message' => 'Command completed successfully',
                    'names' => $names,
                    'clTRID' => $clTRID,
                    'svTRID' => $svTRID,
                ];
            }
        } else {
            // Unsupported launch check type/phase
            sendEppError($conn, $db, 2307, 'Unsupported launch check type or phase', $clTRID, $trans);
            return;
        }
    } else {
        $names = [];
        foreach ($domains as $domain) {
            $domainName = (string) $domain;
            $domainEntry = [$domainName];

            $parts = extractDomainAndTLD($domainName);
            $label = $parts['domain'];

            $stmt = $db->prepare("
                SELECT 'taken' AS type FROM domain WHERE name = :domainName
                UNION ALL
                SELECT type FROM reserved_domain_names WHERE name = :label
                LIMIT 1
            ");
            $stmt->bindParam(':domainName', $domainName, PDO::PARAM_STR);
            $stmt->bindParam(':label', $label, PDO::PARAM_STR);
            $stmt->execute();
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            $reserved = $result && $result['type'] !== 'taken';
            $required = allocationTokenRequired($db, $domainName, 'create', (bool)$reserved);
            $valid = $allocation_token !== null &&
                allocationTokenValid($db, $domainName, $allocation_token, 'create', $clid);
            if ($result && $result['type'] === 'taken') {
                $domainEntry[] = 0;
                $domainEntry[] = 'In use';
            } elseif (($required && !$valid) || ($allocation_token !== null && !$valid)) {
                $domainEntry[] = 0;
                $domainEntry[] = $allocation_token !== null ? 'Allocation Token mismatch' :
                    ($reserved ? ucfirst($result['type']) : 'Allocation Token required');
            } else {
                $domainEntry[] = 1;
            }

            // Append this domain entry to names
            $names[] = $domainEntry;

            if ($fee_check !== null) {
                $commands = $fee_check->children('urn:ietf:params:xml:ns:epp:fee-1.0')->command;
                $feeResponses = [];
                $feeClass = null;
                $parts = extractDomainAndTLD($domainName);
                $stmt = $db->prepare('SELECT id FROM domain_tld WHERE tld = ? LIMIT 1');
                $stmt->execute(['.' . $parts['tld']]);
                $tld_id = $stmt->fetchColumn();
                $stmt->closeCursor();
                foreach ($commands as $command) {
                    $attributes = $command->attributes();
                    $name = (string)($attributes['name'] ?? '');
                    if (!in_array($name, ['create', 'renew', 'transfer', 'restore', 'delete', 'update'], true) ||
                        isset($attributes['phase']) || isset($attributes['subphase'])) {
                        sendEppError($conn, $db, 2004, 'Unsupported fee command or phase', $clTRID, $trans);
                        return;
                    }

                    $feePeriod = $command->children('urn:ietf:params:xml:ns:epp:fee-1.0')->period;
                    $period = count($feePeriod) ? (int)$feePeriod : 1;
                    $unit = count($feePeriod) ? (string)($feePeriod->attributes()['unit'] ?? '') : 'y';
                    if ($period < 1 || $period > 99 || !in_array($unit, ['y', 'm'], true)) {
                        sendEppError($conn, $db, 2004, 'Invalid fee period', $clTRID, $trans);
                        return;
                    }
                    $months = $unit === 'y' ? $period * 12 : $period;
                    $price = null;
                    if ($tld_id && ($name === 'restore' || ($months >= 12 && $months <= 120 && $months % 12 === 0))) {
                        if ($name === 'restore') {
                            $price = getDomainRestorePrice($db, $tld_id, getClid($db, $clid), $feeCurrency);
                        } elseif (in_array($name, ['create', 'renew', 'transfer'], true)) {
                            $quote = getDomainPrice($db, $domainName, $tld_id, $months, $name,
                                getClid($db, $clid), $feeCurrency);
                            if (($quote['type'] ?? 'not_found') !== 'not_found') {
                                $price = $quote['price'];
                                $feeClass = $quote['type'] === 'regular' ? 'standard' : $quote['type'];
                            }
                        }
                    }
                    $feeResponses[] = [
                        'command' => $name, 'period' => $period, 'period_unit' => $unit,
                        'standard' => $name === 'restore' || $feeClass === 'standard',
                        'avail' => $price !== null ? 1 : 0,
                        'fee' => $price, 'name' => $domainName,
                        'reason' => $price === null ? 'Fee unavailable for this command or period' : null,
                    ];
                }
                $fees[] = ['class' => $feeClass, 'commands' => $feeResponses];
            }
        }

        $svTRID = generateSvTRID();
        $response = [
            'command' => 'check_domain',
            'resultCode' => 1000,
            'lang' => 'en-US',
            'message' => 'Command completed successfully',
            'names' => $names,
            'clTRID' => $clTRID,
            'svTRID' => $svTRID,
        ];
        if ($fee_check !== null) {
            $response['fees'] = $fees;
            $response['fee_currency'] = $feeCurrency;
        }
    }

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    if (is_array($names)) {
        $names = implode(',', array_column($names, 0));
    }
    updateTransaction($db, 'check', 'domain', $names, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}