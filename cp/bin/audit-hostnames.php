<?php

/*
 * Namingo Registry
 * Copyright (c) 2026 Namingo contributors
 * SPDX-License-Identifier: MIT
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "Hostname audit stopped. " . $e->getMessage() . PHP_EOL);
    exit(1);
});

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap/helper.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
$dotenv->required('DB_DRIVER')->allowedValues(['mysql', 'pgsql']);
$dotenv->required(['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);
$driver = $_ENV['DB_DRIVER'];
$dsn = "$driver:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_DATABASE']}";
$db = new PDO($dsn . ($driver === 'mysql' ? ';charset=utf8mb4' : ''), $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']);

$hosts = $db->prepare('SELECT id, clid, name FROM host WHERE id > ? ORDER BY id LIMIT 1000');
$lastId = $checked = $invalid = 0;
do {
    $hosts->execute([$lastId]);
    $rows = $hosts->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $host) {
        $lastId = $host['id'];
        $checked++;
        if (!isValidAsciiHostname($host['name'])) {
            $invalid++;
            printf("Host ID %s, registrar ID %s, name %s\n", $lastId, $host['clid'], json_encode($host['name'], JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }
} while (count($rows) === 1000);

echo "Checked $checked hosts. $invalid require review.\n";
exit($invalid ? 2 : 0);
