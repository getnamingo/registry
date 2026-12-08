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

/** Find the actual create response for EPP-originated applications. */
function launchOriginalTransaction($db, int $registrarId, string $name, string $applicationID): ?array {
    global $c, $transactionPool;
    $transactionDb = null;
    try {
        $table = 'registryTransaction.transaction_identifier';
        if ($c['db_type'] === 'pgsql') {
            $transactionDb = $transactionPool->get(1.0);
            if (!$transactionDb) {
                return null;
            }
            $db = $transactionDb;
            $table = 'transaction_identifier';
        }
        $stmt = $db->prepare("SELECT clTRID, svTRID FROM $table WHERE registrar_id = ? " .
            "AND cmd = 'create' AND obj_type = 'domain' AND obj_id = ? " .
            "AND svTRIDframe LIKE ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$registrarId, $name, '%<launch:applicationID>' . $applicationID . '</launch:applicationID>%']);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $record && !empty($record['svTRID']) ? $record : null;
    } finally {
        if ($transactionDb) {
            $transactionPool->put($transactionDb);
        }
    }
}

function processPoll($conn, $db, $xml, $clid, $trans, bool $maintenanceNegotiated, bool $balancePollSupported, bool $balanceUnhandled = false) {
    $clTRID = (string) $xml->command->clTRID;
    $node = $xml->command->poll;

    $response = [];
    $result = null;
    $id = null;
    $next_msg_id = null;

    $opAttr = $node->attributes()->op ?? null;
    $op = $opAttr !== null ? (string) $opAttr : '';

    $clid = getClid($db, $clid);

    if ($op === '') {
        sendEppError($conn, $db, 2003, 'Missing poll op attribute', $clTRID, $trans);
        return;
    }
    if ($op !== 'ack' && $op !== 'req') {
        sendEppError($conn, $db, 2005, 'Invalid poll op attribute', $clTRID, $trans);
        return;
    }

    if ($op === 'ack') {
        $msgIdAttr = $node->attributes()->msgID ?? null;
        $id = $msgIdAttr !== null ? (string) $msgIdAttr : '';

        if ($id === '') {
            sendEppError($conn, $db, 2003, 'Missing poll msgID for ack', $clTRID, $trans);
            return;
        }

        $stmt = $db->prepare("SELECT id FROM poll WHERE registrar_id = :registrar_id AND id = :id LIMIT 1");
        $stmt->execute([':registrar_id' => $clid, ':id' => $id]);
        $ack_id = $stmt->fetchColumn();
        $stmt->closeCursor();

        if (!$ack_id) {
            sendEppError($conn, $db, 2303, 'Poll message does not exist', $clTRID, $trans);
            return;
        }

        $stmt = $db->prepare("DELETE FROM poll WHERE registrar_id = :registrar_id AND id = :id");
        $stmt->execute([':registrar_id' => $clid, ':id' => $id]);

        $stmt = $db->prepare("SELECT id FROM poll WHERE registrar_id = :registrar_id ORDER BY id ASC LIMIT 1");
        $stmt->execute([':registrar_id' => $clid]);
        $next_msg_id = $stmt->fetchColumn();
        $stmt->closeCursor();

        $response['resultCode'] = $next_msg_id ? 1000 : 1300;
    } else {
        // $op === 'req'
        $stmt = $db->prepare('SELECT id, qdate, msg, msg_type, obj_name_or_id,
            obj_trStatus AS "obj_trStatus", obj_reID AS "obj_reID", obj_reDate AS "obj_reDate",
            obj_acID AS "obj_acID", obj_acDate AS "obj_acDate", obj_exDate AS "obj_exDate"
            FROM poll WHERE registrar_id = :registrar_id ORDER BY id ASC LIMIT 1');
        $stmt->execute([':registrar_id' => $clid]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $id = $result['id'] ?? null;
        $response['resultCode'] = $id ? 1301 : 1300;
    }

    $stmt = $db->prepare("SELECT COUNT(id) AS counter FROM poll WHERE registrar_id = :registrar_id");
    $stmt->execute([':registrar_id' => $clid]);
    $counter = $stmt->fetchColumn();
    $stmt->closeCursor();

    $response['command'] = 'poll';
    $response['count'] = $counter;
    if ($next_msg_id) {
        $response['id'] = $next_msg_id;
    } else {
        $response['id'] = $id;
    }
    $response['msg'] = $result['msg'] ?? null;
    $response['poll_msg_type'] = $result['msg_type'] ?? null;
    if ($response['resultCode'] === 1301 && $response['poll_msg_type'] === 'launchFinal') {
        $payload = json_decode((string)$response['msg'], true);
        if (!is_array($payload) || !in_array($payload['status'] ?? null, ['allocated', 'rejected'], true) ||
            empty($payload['name']) || empty($payload['phase']) || empty($payload['applicationID'])) {
            sendEppError($conn, $db, 2400, 'Invalid launch poll payload', $clTRID, $trans);
            return;
        }
        $response['poll_msg_type'] = 'launchFinal';
        $response['launch'] = $payload;
        $response['msg'] = $payload['status'] === 'allocated'
            ? 'Launch application allocated' : 'Launch application rejected';
        $response['pa_svTRID'] = 'CP-' . $payload['applicationID'];
        try {
            $original = launchOriginalTransaction($db, (int)$clid,
                $payload['name'], $payload['applicationID']);
            if ($original) {
                $response['pa_svTRID'] = $original['svTRID'];
                if (!empty($original['clTRID']) && !str_starts_with($original['clTRID'], 'client-not-provided-')) {
                    $response['pa_clTRID'] = $original['clTRID'];
                }
            }
        } catch (Throwable $e) {
            // CP-created applications have no original EPP create transaction.
        }
    }
    if ($response['poll_msg_type'] === 'maintenance') {
        $response['maintenance'] = json_decode($result['msg'], true);
        if (!is_array($response['maintenance']) || !isset($response['maintenance']['pollType'])) {
            sendEppError($conn, $db, 2400, 'Invalid maintenance poll payload', $clTRID, $trans);
            return;
        }
        $response['msg'] = 'Registry Maintenance Notification';
        $response['unhandled_maintenance'] = !$maintenanceNegotiated;
    }
    $response['lang'] = 'en-US';
    $qdate = str_replace(' ', 'T', $result['qdate'] ?? '') . 'Z';
    $response['qDate'] = $qdate;

    if ($response['poll_msg_type'] === 'lowBalance') {
        // Old clients can still ack a plain text alert without negotiating Balance.
        $response['msg'] = 'Low Balance';
        if ($balancePollSupported) {
        try {
            $snapshot = json_decode((string)($result['msg'] ?? ''), true);
            if (is_array($snapshot) && ($snapshot['mapping'] ?? null) === 'balance-0.4') {
                $response['balance'] = array_intersect_key($snapshot, array_flip([
                    'currency', 'balanceAvailable', 'creditLine', 'cashBalance',
                    'notificationThreshold', 'executionLimit'
                ]));
                $currency = (string)($response['balance']['currency'] ?? '');
                if (!preg_match('/^[A-Z]{3}$/D', $currency) ||
                    !(new \Money\Currencies\ISOCurrencies())->contains(new \Money\Currency($currency))) {
                    throw new UnexpectedValueException('Invalid low-balance currency');
                }
                foreach (['balanceAvailable', 'creditLine', 'cashBalance', 'executionLimit', 'notificationThreshold'] as $key) {
                    if (!isset($response['balance'][$key]) ||
                        !preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/D', (string)$response['balance'][$key])) {
                        throw new UnexpectedValueException('Invalid low-balance snapshot');
                    }
                }
            } else {
                // Old queued notifications contain no complete cash snapshot.
                $response['balance'] = registrarEppBalance($db, (int)$clid);
            }
        } catch (Throwable $e) {
            $response['balance'] = null;
        }
        if ($response['balance'] === null) {
            sendEppError($conn, $db, 2400, 'Balance data unavailable', $clTRID, $trans);
            return;
        }
        $response['unhandled_balance'] = $balanceUnhandled;
        }
    } elseif ($response['poll_msg_type'] === 'domainTransfer') {
        $response['name'] = $result['obj_name_or_id'];
        $response['obj_trStatus'] = $result['obj_trStatus'];
        $response['obj_reID'] = $result['obj_reID'];
        $response['obj_reDate'] = str_replace(' ', 'T', $result['obj_reDate']) . 'Z';
        $response['obj_acID'] = $result['obj_acID'];
        $response['obj_acDate'] = str_replace(' ', 'T', $result['obj_acDate']) . 'Z';
        if ($result['obj_exDate']) {
            $response['obj_exDate'] = str_replace(' ', 'T', $result['obj_exDate']) . 'Z';
        }
        $response['obj_type'] = 'domain';
        $response['obj_id'] = $result['obj_name_or_id'];
    } elseif ($response['poll_msg_type'] === 'contactTransfer') {
        $response['identifier'] = $result['obj_name_or_id'];
        $response['obj_trStatus'] = $result['obj_trStatus'];
        $response['obj_reID'] = $result['obj_reID'];
        $response['obj_reDate'] = str_replace(' ', 'T', $result['obj_reDate']) . 'Z';
        $response['obj_acID'] = $result['obj_acID'];
        $response['obj_acDate'] = str_replace(' ', 'T', $result['obj_acDate']) . 'Z';
        $response['obj_type'] = 'contact';
        $response['obj_id'] = $result['obj_name_or_id'];
    }

    $response['clTRID'] = $clTRID;
    $response['svTRID'] = generateSvTRID();

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    updateTransaction($db, 'poll', null, $response['id'], $response['resultCode'], 'Command completed successfully', $response['svTRID'], $xml, $trans);
    sendEppResponse($conn, $xml);
}
