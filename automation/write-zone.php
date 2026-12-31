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

require_once 'vendor/autoload.php';

use Badcow\DNS\Zone;
use Badcow\DNS\Rdata\Factory;
use Badcow\DNS\ResourceRecord;
use Badcow\DNS\Classes;
use Badcow\DNS\ZoneBuilder;
use Badcow\DNS\AlignedBuilder;
use Swoole\Coroutine;

$c = require_once 'config.php';
require_once 'helpers.php';

function isValidZoneHost(string $hostname): bool
{
    return str_contains($hostname, '.') && !str_ends_with($hostname, '.')
        && filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
}

$logFilePath = '/var/log/namingo/write_zone.log';
$log = setupLogger($logFilePath, 'Zone_Generator');
$log->info('job started.');

$pdoConfig = (new Swoole\Database\PDOConfig())
        ->withDriver($c['db_type'])
        ->withHost($c['db_host'])
        ->withPort($c['db_port'])
        ->withDbName($c['db_database'])
        ->withUsername($c['db_username'])
        ->withPassword($c['db_password']);
if ($c['db_type'] === 'mysql') {
    $pdoConfig->withCharset('utf8mb4');
}
$pool = new Swoole\Database\PDOPool($pdoConfig);

Swoole\Runtime::enableCoroutine();
Coroutine::create(function () use ($pool, $log, $c) {
    try {
        $pdo = $pool->get();
        $sth = $pdo->prepare('SELECT id, tld FROM domain_tld');
        $sth->execute();

        $serial = generateSerial($c['dns_serial'] ?? 1);
        $dnsReload = filter_var($c['dns_reload'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $dnsServer = strtolower(trim((string) ($c['dns_server'] ?? '')));

        $tlds = [];
        while (list($id, $tld) = $sth->fetch(PDO::FETCH_NUM)) {
            $cleanedTld = ltrim(strtolower($tld), '.');
            $zoneConfig = $c['dns_zones'][$cleanedTld] ?? [];
            // A per-zone NS list replaces the global list in full.
            $nameservers = $zoneConfig['ns'] ?? $c['ns'];
            if (!is_array($nameservers) || $nameservers === []) {
                $log->error("No valid nameserver list configured for {$cleanedTld}; skipping zone.");
                continue;
            }
            $soaConfig = $zoneConfig['soa'] ?? [];
            $zone = new Zone($cleanedTld.'.');
            $zone->setDefaultTtl($zoneConfig['ttl'] ?? 3600);

            $soa = new ResourceRecord;
            $soa->setName('@');
            $soa->setClass(Classes::INTERNET);
            $soa->setRdata(Factory::Soa(
                rtrim($soaConfig['mname'] ?? $nameservers['ns1'] ?? reset($nameservers), '.') . '.',
                rtrim($soaConfig['rname'] ?? $c['dns_soa'], '.') . '.',
                $serial, 
                $soaConfig['refresh'] ?? 900,
                $soaConfig['retry'] ?? 1800,
                $soaConfig['expire'] ?? 3600000,
                $soaConfig['minimum'] ?? 3600
            ));
            $zone->addResourceRecord($soa);

            foreach ($nameservers as $ns) {
                $nsRecord = new ResourceRecord;
                $nsRecord->setName($cleanedTld . '.');
                $nsRecord->setClass(Classes::INTERNET);
                $nsRecord->setRdata(Factory::Ns(rtrim($ns, '.') . '.'));
                $zone->addResourceRecord($nsRecord);
            }

            // Include custom records if the file exists
            $customRecordsFile = "/opt/registry/automation/{$cleanedTld}.php";

            if (file_exists($customRecordsFile)) {
                $log->info("Loading custom records for {$cleanedTld} from {$customRecordsFile}.");
                $customRecords = require $customRecordsFile;

                foreach ($customRecords as $record) {
                    try {
                        $customRecord = new ResourceRecord;
                        $customRecord->setName($record['name']);
                        $customRecord->setClass(Classes::INTERNET);
                        $customRecord->setRdata(Factory::{$record['type']}(...$record['parameters']));
                        $zone->addResourceRecord($customRecord);
                    } catch (Throwable $e) {
                        $log->error("Failed to add custom record for {$cleanedTld}: " . $e->getMessage());
                    }
                }
            }

            // Fetch publishable domains for this TLD
            $sthDomains = $pdo->prepare(
                "SELECT domain.id, domain.name
                 FROM domain
                 WHERE domain.tldid = :id
                   AND COALESCE(domain.rgpstatus, '') NOT IN ('redemptionPeriod', 'pendingDelete')
                   AND (
                       domain.exdate > CURRENT_TIMESTAMP
                       OR domain.rgpstatus = 'pendingRestore'
                   )
                   AND NOT EXISTS (
                       SELECT 1
                       FROM domain_status
                       WHERE domain_status.domain_id = domain.id
                         AND (
                             domain_status.status IN ('clientHold', 'serverHold')
                             OR (domain_status.status = 'pendingDelete' AND COALESCE(domain.rgpstatus, '') <> 'pendingRestore')
                         )
                   )
                 ORDER BY domain.name"
            );

            $sthDomains->execute([':id' => $id]);

            while (list($did, $dname) = $sthDomains->fetch(PDO::FETCH_NUM)) {
                $dname_clean = $dname;
                $dname_clean = ($dname_clean == "$tld.") ? '@' : $dname_clean;

                // NS records for the domain
                $hasDelegation = false;
                $sthNsRecords = $pdo->prepare('SELECT DISTINCT host.id, host.name FROM domain_host_map INNER JOIN host ON domain_host_map.host_id = host.id WHERE domain_host_map.domain_id = :did');
                $sthNsRecords->execute([':did' => $did]);
                while (list($hostId, $hname) = $sthNsRecords->fetch(PDO::FETCH_NUM)) {
                    if (!isValidZoneHost($hname)) {
                        $log->error("Skipping invalid NS target for host ID {$hostId} in domain ID {$did} ({$cleanedTld}).");
                        continue;
                    }
                    $nsRecord = new ResourceRecord;
                    $nsRecord->setName($dname_clean . '.');
                    $nsRecord->setClass(Classes::INTERNET);
                    $nsRecord->setRdata(Factory::Ns($hname . '.'));
                    $zone->addResourceRecord($nsRecord);
                    $hasDelegation = true;
                }

                // A/AAAA records for the domain
                $sthHostRecords = $pdo->prepare("SELECT host.id, host.name, host_addr.ip, host_addr.addr FROM host INNER JOIN host_addr ON host.id = host_addr.host_id WHERE host.domain_id = :did ORDER BY host.name");
                $sthHostRecords->execute([':did' => $did]);
                while (list($hostId, $hname, $type, $addr) = $sthHostRecords->fetch(PDO::FETCH_NUM)) {
                    if (!isValidZoneHost($hname)) {
                        $log->error("Skipping invalid glue for host ID {$hostId} in domain ID {$did} ({$cleanedTld}).");
                        continue;
                    }
                    $hname_clean = $hname;
                    $hname_clean = ($hname_clean == "$tld.") ? '@' : $hname_clean;
                    $record = new ResourceRecord;
                    $record->setName($hname_clean . '.');
                    $record->setClass(Classes::INTERNET);

                    if ($type == 'v4') {
                        $record->setRdata(Factory::A($addr));
                    } else {
                        $record->setRdata(Factory::AAAA($addr));
                    }

                    $zone->addResourceRecord($record);
                }

                // Publish DS records only at a delegation.
                if (!$hasDelegation) {
                    continue;
                }

                $sthDS = $pdo->prepare("SELECT keytag, alg, digesttype, digest FROM secdns WHERE domain_id = :did");
                $sthDS->execute([':did' => $did]);
                while (list($keytag, $alg, $digesttype, $digest) = $sthDS->fetch(PDO::FETCH_NUM)) {
                    $dsRecord = new ResourceRecord;
                    $dsRecord->setName($dname_clean . '.');
                    $dsRecord->setClass(Classes::INTERNET);
                    $dsRecord->setRdata(Factory::Ds($keytag, $alg, hex2bin($digest), $digesttype));
                    $zone->addResourceRecord($dsRecord);
                }
            }

            if (isset($c['zone_mode']) && $c['zone_mode'] === 'nice') {
                $builder = new AlignedBuilder();
            } else {
                $builder = new ZoneBuilder();
            }
            $completed_zone = $builder->build($zone);

            $basePath = match ($dnsServer) {
                'bind'    => '/var/lib/bind',
                'knot'    => '/var/lib/knot/zones',
                'cascade' => '/var/lib/cascade/zones',
                default   => null,
            };

            if ($basePath === null) {
                $configuredServer = $dnsServer !== '' ? $dnsServer : '(not set)';

                $log->error("Unsupported DNS server '{$configuredServer}'. Supported values: bind, knot, cascade.");
                continue;
            }

            $tmpPath = "{$basePath}/.{$cleanedTld}.zone.new";
            $finalPath = "{$basePath}/{$cleanedTld}.zone";

            if (file_put_contents($tmpPath, $completed_zone, LOCK_EX) === false) {
                $log->error("Failed to write temporary zone file for {$cleanedTld}.");
                continue;
            }

            if (!chmod($tmpPath, 0644)) {
                unlink($tmpPath);
                $log->error("Failed to set permissions on zone file for {$cleanedTld}.");
                continue;
            }

            // Validate generated zone before publishing it
            if (file_exists($finalPath)    && filesize($tmpPath) === filesize($finalPath) && md5_file($tmpPath) === md5_file($finalPath)) {
                unlink($tmpPath);
                $log->info("Zone file unchanged for {$cleanedTld}, skipping validation and reload.");
                continue;
            }

            if (!validateZoneFile($dnsServer, $cleanedTld, $tmpPath, $log)) {
                unlink($tmpPath);
                $log->error("Skipping publication for {$cleanedTld} because validation failed.");
                continue;
            }

            if (!rename($tmpPath, $finalPath)) {
                unlink($tmpPath);
                $log->error("Failed to publish zone file for {$cleanedTld}.");
                continue;
            }

            $tlds[] = $cleanedTld;
            $log->info("Zone file updated for {$cleanedTld}.");
        }

        foreach ($tlds as $cleanedTld) {
            if (!$dnsReload) {
                $log->info("DNS reload disabled by configuration; skipping reload for {$cleanedTld}.");
                continue;
            }

            $reload = match ($dnsServer) {
                'bind'    => ['BIND', 'rndc reload ' . escapeshellarg($cleanedTld . '.')],
                'knot'    => ['Knot DNS', 'knotc zone-reload ' . escapeshellarg($cleanedTld . '.')],
                'cascade' => ['Cascade', 'cascade zone reload ' . escapeshellarg($cleanedTld)],
                default   => null,
            };

            if ($reload === null) {
                $configuredServer = $dnsServer !== '' ? $dnsServer : '(not set)';
                $log->error("Unsupported DNS server '{$configuredServer}'. Supported values: bind, knot, cascade.");
                continue;
            }

            [$serverName, $command] = $reload;

            $output = [];
            $returnVar = 0;

            exec($command . ' 2>&1', $output, $returnVar);

            if ($returnVar !== 0) {
                $log->error("Failed to reload {$serverName} for {$cleanedTld}. Output: " . implode(' ', $output) . " Code: {$returnVar}");
                continue;
            }

            $log->info("{$serverName} successfully reloaded zone {$cleanedTld}.");
        }

        $log->info('job finished successfully.');
    } catch (PDOException $e) {
        $log->error('Database error: ' . $e->getMessage());
    } catch (Throwable $e) {
        $log->error('Error: ' . $e->getMessage());
    } finally {
        $pool->put($pdo);
    }
});