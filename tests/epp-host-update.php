<?php
declare(strict_types=1);

/*
 * Namingo Registry
 *
 * Copyright (c) 2023-2026 Association NAMINGO
 * Copyright (c) 2025-2026 Namingo contributors
 *
 * Licensed under the MIT License.
 * SPDX-License-Identifier: MIT
 */

require_once __DIR__ . '/../epp/src/epp-update.php';

// Exercise the syntax guard without a database, Swoole or an EPP socket.
function sendEppError($conn, $db, $code, $message, $clTRID, $trans) {
    $conn->errors[] = [$code, $message, $clTRID, $trans];
}

final class HostLookupReached extends RuntimeException {}

$db = new class {
    public function prepare(string $sql): never {
        throw new HostLookupReached($sql);
    }
};

set_error_handler(static function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$failures = 0;
foreach ([
    'address under chg' => ['<host:chg><host:addr ip="v4">192.0.2.57</host:addr></host:chg>', 'host:chg requires host:name'],
    'empty chg' => ['<host:chg/>', 'host:chg requires host:name'],
    'empty name' => ['<host:chg><host:name/></host:chg>', 'host:chg requires host:name'],
    'blank name' => ['<host:chg><host:name>   </host:name></host:chg>', 'host:chg requires host:name'],
    'duplicate names' => ['<host:chg><host:name>ns2.example.test</host:name><host:name>ns3.example.test</host:name></host:chg>', 'host:chg requires exactly one host:name'],
    'malformed rename with address add' => ['<host:add><host:addr ip="v4">192.0.2.57</host:addr></host:add><host:chg/>', 'host:chg requires host:name'],
    'valid rename' => ['<host:chg><host:name>ns2.example.test</host:name></host:chg>', null],
    'address add' => ['<host:add><host:addr ip="v4">192.0.2.57</host:addr></host:add>', null],
    'address remove' => ['<host:rem><host:addr ip="v4">192.0.2.57</host:addr></host:rem>', null],
] as $label => [$change, $expected]) {
    $xml = new SimpleXMLElement(
        '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><command><update>'
        . '<host:update xmlns:host="urn:ietf:params:xml:ns:host-1.0">'
        . '<host:name>ns1.example.test</host:name>' . $change
        . '</host:update></update><clTRID>test-host-update</clTRID></command></epp>'
    );
    $xml->registerXPathNamespace('host', 'urn:ietf:params:xml:ns:host-1.0');
    $conn = (object) ['errors' => []];
    $reachedLookup = false;

    try {
        processHostUpdate($conn, $db, $xml, 'registrar', 'mysql', 123);
    } catch (HostLookupReached $e) {
        $reachedLookup = $e->getMessage() === 'SELECT id, clid FROM host WHERE name = ? LIMIT 1';
    }

    $ok = $expected === null
        ? $reachedLookup && $conn->errors === []
        : !$reachedLookup && $conn->errors === [[2005, $expected, 'test-host-update', 123]];
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$ok) {
        $failures++;
    }
}
restore_error_handler();
exit($failures === 0 ? 0 : 1);
