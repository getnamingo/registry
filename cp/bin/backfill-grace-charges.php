<?php

/*
 * Namingo Registry
 * Copyright (c) 2026 Namingo contributors
 * SPDX-License-Identifier: MIT
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$usage = "Usage: php bin/backfill-grace-charges.php [--dry-run | --apply --assume-unchanged-currency] [--registrar=ID]\n";
$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$registrar = null;
foreach ($args as $arg) {
    if ($arg === '--help') {
        echo $usage;
        exit(0);
    }
    if ($registrar === null && preg_match('/^--registrar=([1-9][0-9]*)$/D', $arg, $match)) {
        $registrar = $match[1];
    } elseif (!in_array($arg, ['--dry-run', '--apply', '--assume-unchanged-currency'], true)) {
        fwrite(STDERR, $usage);
        exit(1);
    }
}
if ($apply && (in_array('--dry-run', $args, true) || !in_array('--assume-unchanged-currency', $args, true))) {
    fwrite(STDERR, $usage . "Only apply after verifying the historical currency of each selected registrar.\n");
    exit(1);
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "Backfill stopped. " . $e->getMessage() . PHP_EOL);
    exit(1);
});

require __DIR__ . '/../vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();
$dotenv->required('DB_DRIVER')->allowedValues(['mysql', 'pgsql']);
$dotenv->required(['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);
$driver = $_ENV['DB_DRIVER'];
$dsn = "$driver:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_DATABASE']}";
$db = new PDO($dsn . ($driver === 'mysql' ? ';charset=utf8mb4' : ''), $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']);

date_default_timezone_set('UTC');
$now = new DateTimeImmutable($db->query('SELECT CURRENT_TIMESTAMP(3)')->fetchColumn());
$since = $now->modify('-45 days')->format('Y-m-d H:i:s.v');
$fiveDays = $now->modify('-5 days')->format('Y-m-d H:i:s.v');
$filter = $registrar === null ? '' : ' AND registrar_id = ?';
$params = $registrar === null ? [$since, $fiveDays] : [$since, $fiveDays, $registrar];

// Both ledgers lack historical currency. Only consider exact, one-to-one matches.
$payments = $db->prepare("SELECT id, registrar_id, date, description, -amount AS cost, gateway, gateway_reference
                         FROM payment_history WHERE date > ?
                           AND (date > ? OR description LIKE 'autoRenew domain %' OR amount > 0) $filter
                           AND description LIKE '% domain %'");
$payments->execute($params);
$debits = $credits = $linked = [];
while ($p = $payments->fetch(PDO::FETCH_ASSOC)) {
    $description = strtolower($p['description']);
    $owner = $p['registrar_id'];
    if ($p['gateway'] === 'domain_charge' && preg_match('/^\d+:[^:]+:(\d+)$/D', $p['gateway_reference'] ?? '', $m)) {
        $linked[$m[1]] = true;
    } elseif ($p['cost'] < 0 && preg_match('/provides a credit .* domain (\S+) (?:for period|during)/', $description, $m)) {
        $credits[$owner][$m[1]] = true;
    } elseif ($p['cost'] > 0 && $p['gateway'] === null && $p['gateway_reference'] === null
        && preg_match('/^(create|renew|transfer|autorenew) domain \S+ for period [0-9]+ month$/D', $description)) {
        $debits["$owner $description {$p['cost']}"][] = $p;
    }
}

$from = $driver === 'pgsql' ? '"fromS"' : 'fromS';
$to = $driver === 'pgsql' ? '"toS"' : 'toS';
$history = $db->prepare("SELECT id, registrar_id, date, command, LOWER(domain_name) AS name,
                                length_in_months, $from AS start_date, $to AS end_date, amount
                         FROM statement WHERE date > ? AND (date > ? OR command IN ('autoRenew', 'restore')) $filter");
$history->execute($params);
$statements = $restores = [];
while ($s = $history->fetch(PDO::FETCH_ASSOC)) {
    $owner = $s['registrar_id'];
    $name = $s['name'];
    // The renewal bundled with a restore shares its original expiry date.
    if ($s['command'] === 'restore') {
        $restores[$owner][$name][$s['start_date']] = true;
        continue;
    }
    // Application fees use create with no extension to the registration period.
    if (isset($linked[$s['id']]) || $s['amount'] <= 0
        || ($s['command'] === 'create' && $s['start_date'] === $s['end_date'])) {
        continue;
    }
    $description = strtolower("{$s['command']} domain $name for period {$s['length_in_months']} MONTH");
    $statements["$owner $description {$s['amount']}"][] = $s;
}

$domain = $db->prepare("SELECT d.id, d.crdate, d.trdate, d.rgpstatus, d.rgpresTime AS restored, r.currency
                       FROM domain d JOIN registrar r ON r.id = d.clid WHERE d.name = ? AND d.clid = ?"
                       . ($apply ? ' FOR UPDATE' : ''));
$update = $db->prepare("UPDATE payment_history SET gateway = 'domain_charge', gateway_reference = ?
                       WHERE id = ? AND registrar_id = ? AND date = ? AND description = ? AND amount = ?
                         AND gateway IS NULL AND gateway_reference IS NULL");

// The old writers issued the debit and statement as separate inserts.
function sameOperationTime(string $a, string $b): bool
{
    return abs((new DateTimeImmutable($a))->format('Uv') - (new DateTimeImmutable($b))->format('Uv')) <= 5000;
}

$count = $review = 0;
foreach ($statements + $debits as $key => $_) {
    $rows = $statements[$key] ?? [];
    $charges = $debits[$key] ?? [];
    $reason = null;
    if (count($rows) !== 1 || count($charges) !== 1) {
        $reason = 'missing or non-unique match';
    } else {
        $s = $rows[0];
        $p = $charges[0];
        $owner = $s['registrar_id'];
        $name = $s['name'];
        if ($apply) {
            $db->beginTransaction();
        }
        $domain->execute([$name, $owner]);
        $d = $domain->fetch(PDO::FETCH_ASSOC);
        $domain->closeCursor();

        $earliest = min($p['date'], $s['date']);
        // PostgreSQL timestamps the debit at transaction start, before the panel assigns crdate.
        $pgCreate = $driver === 'pgsql' && $s['command'] === 'create';
        if (!$d || in_array($d['rgpstatus'], ['redemptionPeriod', 'pendingDelete', 'pendingRestore'], true)) {
            $reason = 'no active registration for this sponsor';
        } elseif (isset($credits[$owner][$name]) || isset($restores[$owner][$name][$s['start_date']])) {
            $reason = 'prior credit or restore';
        } elseif (!preg_match('/^[A-Z]{3}$/D', $d['currency'])) {
            $reason = 'check registrar currency';
        } elseif (!sameOperationTime($p['date'], $s['date'])) {
            $reason = 'timestamps differ';
        } elseif ($earliest < max($d['trdate'], $d['restored'])
            || ($pgCreate ? $s['date'] : $earliest) < $d['crdate']
            || ($s['command'] === 'create' && $s['start_date'] !== $d['crdate'])
            || ($s['command'] === 'transfer' && (!$d['trdate'] || !sameOperationTime($p['date'], $d['trdate'])))) {
            $reason = 'registration or transfer mismatch';
        } elseif (($s['command'] === 'autoRenew' && ($s['start_date'] <= $since || $s['start_date'] > $p['date']))
            || ($s['command'] === 'create' && $d['crdate'] <= $fiveDays)
            || ($s['command'] === 'transfer' && $d['trdate'] <= $fiveDays)
            || max($s['date'], $p['date']) > $now->format('Y-m-d H:i:s.v')) {
            $reason = 'outside grace period';
        } else {
            $reference = "{$d['id']}:{$d['currency']}:{$s['id']}";
            if ($apply) {
                $update->execute([$reference, $p['id'], $owner, $p['date'], $p['description'], '-' . $s['amount']]);
                if ($update->rowCount() !== 1) {
                    $reason = 'debit changed';
                }
            }
        }
        if ($apply) {
            $db->commit();
        }
    }

    $ids = 'statements=' . implode(',', array_column($rows, 'id')) . ' payments=' . implode(',', array_column($charges, 'id'));
    if ($reason !== null) {
        echo "REVIEW registrar=$key $ids ($reason)\n";
        $review++;
    } else {
        echo ($apply ? 'LINKED' : 'WOULD LINK') . " registrar=$key $ids $reference\n";
        $count++;
    }
}
echo ($apply ? 'Linked' : 'Would link') . " $count, review $review\n";
exit($review ? 2 : 0);
