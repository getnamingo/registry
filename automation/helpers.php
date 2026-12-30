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

use Monolog\Logger;
use MonologPHPMailer\PHPMailerHandler;
use Monolog\Formatter\HtmlFormatter;
use Monolog\Handler\FilterHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\LineFormatter;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use Ds\Map;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Client;
use Money\Money;
use Money\Currency;
use Money\Converter;
use Money\Currencies\ISOCurrencies;
use Money\Exchange\FixedExchange;

/**
 * Sets up and returns a Logger instance.
 * 
 * @param string $logFilePath Full path to the log file.
 * @param string $channelName Name of the log channel (optional).
 * @return Logger
 */
function setupLogger($logFilePath, $channelName = 'app') {
    $log = new Logger($channelName);
    
    // Load email & pushover configuration
    $config = include('/opt/registry/automation/config.php');

    // Console handler (for real-time debugging)
    $consoleHandler = new StreamHandler('php://stdout', Logger::DEBUG);
    $consoleFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u",
        true,
        true
    );
    $consoleHandler->setFormatter($consoleFormatter);
    $log->pushHandler($consoleHandler);

    // File handler - Rotates daily, keeps logs for 14 days
    $fileHandler = new RotatingFileHandler($logFilePath, 14, Logger::DEBUG);
    $fileFormatter = new LineFormatter(
        "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
        "Y-m-d H:i:s.u"
    );
    $fileHandler->setFormatter($fileFormatter);
    $log->pushHandler($fileHandler);

    // Email Handler (For CRITICAL, ALERT, EMERGENCY)
    if (!empty($config['mailer_smtp_host'])) {
        // Create a PHPMailer instance
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $config['mailer_smtp_host'];
            $mail->Username   = $config['mailer_smtp_username'] ?? '';
            $mail->Password   = $config['mailer_smtp_password'] ?? '';
            $mail->SMTPAuth   = $mail->Username !== '';
            $mail->SMTPSecure = $config['mailer_smtp_encryption'] ?? PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
            $mail->Port       = $config['mailer_smtp_port'];
            $mail->setFrom($config['mailer_from'], 'Registry System');
            $mail->addAddress($config['admin_email']);

            // Attach PHPMailer to Monolog
            $mailerHandler = new PHPMailerHandler($mail);
            $mailerHandler->setFormatter(new HtmlFormatter);

            $filteredMailHandler = new FilterHandler($mailerHandler, Logger::ALERT, Logger::EMERGENCY);
            $safeMailHandler = new WhatFailureGroupHandler([$filteredMailHandler]);
            $log->pushHandler($safeMailHandler);
        } catch (Exception $e) {
            error_log("Failed to initialize PHPMailer: " . $e->getMessage());
        }
    }

    return $log;
}

function archiveOldLogs($logFilePath) {
    $logDir = dirname($logFilePath);
    $backupDir = '/opt/backup';
    $lockFile = $backupDir . '/log_archive.lock';

    // Prevent multiple processes from running archive at the same time
    if (file_exists($lockFile)) {
        return; // Another process is already archiving
    }
    touch($lockFile); // Create lock file

    if (!is_dir($backupDir)) {
        mkdir($backupDir, 0755, true);
    }

    $logFiles = glob($logDir . '/*.log'); // Get all log files
    $thresholdDate = strtotime('-14 days'); // Logs older than 14 days

    foreach ($logFiles as $file) {
        if (filemtime($file) < $thresholdDate) {
            $filename = basename($file);
            $monthYear = date('F-Y', filemtime($file));
            $zipPath = $backupDir . "/logs-{$monthYear}.zip";

            // Open or create ZIP archive
            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE) === true) {
                if (!$zip->locateName($filename)) { // Prevent duplicate addition
                    $zip->addFile($file, $filename);
                    unlink($file); // Delete original log after archiving
                }
                $zip->close();
            }
        }
    }

    unlink($lockFile); // Remove lock when done
}

function fetchCount($pdo, $tableName) {
    // Calculate the end of the previous day
    $endOfPreviousDay = date('Y-m-d 23:59:59', strtotime('-1 day'));

    // Prepare the SQL query
    $query = "SELECT COUNT(id) AS count FROM {$tableName} WHERE crdate <= :endOfPreviousDay";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam(':endOfPreviousDay', $endOfPreviousDay);
    $stmt->execute();

    // Fetch and return the count
    $result = $stmt->fetch();
    return $result['count'];
}

function fetchDomainCount($pdo, $tld_id) {
    // Calculate the end of the previous day
    $endOfPreviousDay = date('Y-m-d 23:59:59', strtotime('-1 day'));

    // Prepare the SQL query
    $query = "SELECT COUNT(id) AS count FROM domain WHERE crdate <= :endOfPreviousDay AND tldid = :tldid";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam(':endOfPreviousDay', $endOfPreviousDay);
    $stmt->bindParam(':tldid', $tld_id, PDO::PARAM_INT);
    $stmt->execute();

    // Fetch and return the count
    $result = $stmt->fetch();
    return $result['count'];
}

function fetchNNDNCount($pdo) {
    // Prepare the SQL query
    $query = "SELECT COUNT(name) AS count FROM reserved_domain_names";
    $stmt = $pdo->prepare($query);
    $stmt->execute();

    // Fetch and return the count
    $result = $stmt->fetch();
    return $result['count'];
}

function isIDN($pdo, $tld_id) {
    // Fetch the idn_table value for the given TLD ID
    $query = "SELECT idn_table FROM domain_tld WHERE id = :tldid";
    $stmt = $pdo->prepare($query);
    $stmt->bindParam(':tldid', $tld_id, PDO::PARAM_INT);
    $stmt->execute();
    $result = $stmt->fetch();

    if (!$result || !isset($result['idn_table'])) {
        return false; // default to false if not found
    }

    $idnTable = $result['idn_table'];

    // Check if the value matches the pattern for non-IDN ASCII-only domain labels
    $asciiPattern = '/^(?!-)(?!.*--)[A-Z0-9-]{1,63}(?<!-)(\.(?!-)(?!.*--)[A-Z0-9-]{1,63}(?<!-))*$/i';

    return !preg_match($asciiPattern, $idnTable); // true if it's IDN
}

function checkSpamhaus(string $domain): ?array {
    $codes = [
        '127.0.1.2' => 'low reputation / spam',
        '127.0.1.4' => 'phishing',
        '127.0.1.5' => 'malware',
        '127.0.1.6' => 'botnet C&C',
        '127.0.1.102' => 'abused legitimate domain (spam)',
        '127.0.1.103' => 'abused redirector',
        '127.0.1.104' => 'abused legitimate domain (phishing)',
        '127.0.1.105' => 'abused legitimate domain (malware)',
        '127.0.1.106' => 'abused legitimate domain (botnet C&C)',
    ];
    $answers = dns_get_record(rtrim(strtolower($domain), '.') . '.dbl.spamhaus.org', DNS_A);
    if ($answers === false) {
        throw new RuntimeException('Spamhaus DBL lookup failed for ' . $domain);
    }
    foreach ($answers as $answer) {
        $ip = $answer['ip'] ?? '';
        if (str_starts_with($ip, '127.255.255.') || $ip === '127.0.1.255') {
            throw new RuntimeException('Spamhaus DBL DNSBL error ' . $ip . ' for ' . $domain);
        }
        if (isset($codes[$ip])) {
            return ['category' => $codes[$ip], 'code' => $ip];
        }
        if (str_starts_with($ip, '127.0.1.')) {
            throw new RuntimeException('Unrecognized Spamhaus DBL code ' . $ip);
        }
    }
    return null;
}

// Function to fetch and cache the NetAPI compromised domains list. This file imports
// Swoole's HTTP client as Client, so Guzzle is named in full.
function getNetapiData($cache, $cacheKey, $netapiUrl) {
    // Check if data is cached
    $cachedFile = $cache->getItem($cacheKey);

    if (!$cachedFile->isHit()) {
        // Data is not cached, download it
        $httpClient = new \GuzzleHttp\Client(['timeout' => 120]);
        $response = $httpClient->get($netapiUrl);
        $fileContent = $response->getBody()->getContents();

        // Cache the file content
        $cachedFile->set($fileContent);
        $cachedFile->expiresAfter(86400); // Cache for 1 day, the list is refreshed daily
        $cache->save($cachedFile);

        return processNetapiData($fileContent);
    } else {
        // Retrieve data from cache
        $fileContent = $cachedFile->get();
        return processNetapiData($fileContent);
    }
}

// Function to process the NetAPI list: one domain per line, comment lines start with #
function processNetapiData($fileContent) {
    $map = new \Ds\Map();

    foreach (explode("\n", $fileContent) as $line) {
        $domain = strtolower(rtrim(trim($line), '.'));
        if ($domain === '' || $domain[0] === '#') {
            continue;
        }
        $map->put($domain, true);
    }

    return $map;
}

// Function to check if a domain is in the NetAPI compromised domains list
function checkNetapi($domain, Map $netapiData) {
    return $netapiData->get(strtolower($domain), false);
}

function processAbuseDetection(PDO $pdo, string $domain, int $clid, string $abuseType,
    string $evidenceLink, $log, int $tldId, int $scanRunId, string $source, ?string $sourceCode = null): bool {
    $check = $pdo->prepare("SELECT id FROM support_tickets
        WHERE category_id = 8 AND reported_domain = ? AND nature_of_abuse = ?
          AND (status IN ('Open', 'In Progress') OR date_created >= ?)
        ORDER BY id DESC LIMIT 1");
    $check->execute([$domain, $abuseType, gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
    if ($check->fetchColumn() !== false) {
        return false;
    }

    $userStmt = $pdo->prepare('SELECT user_id FROM registrar_users WHERE registrar_id = ? ORDER BY user_id LIMIT 1');
    $userStmt->execute([$clid]);
    $userId = $userStmt->fetchColumn();
    if ($userId === false) {
        $userId = $pdo->query("SELECT id FROM users WHERE roles_mask = 0 ORDER BY id LIMIT 1")->fetchColumn();
    }
    if ($userId === false) {
        throw new RuntimeException('Cannot create abuse case: no registrar or registry admin user');
    }

    $pdo->beginTransaction();
    try {
        $isPostgres = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $insertSql = "INSERT INTO support_tickets
            (user_id, category_id, subject, message, status, priority,
             reported_domain, nature_of_abuse, evidence, relevant_urls,
             date_of_incident, date_created, last_updated)
            VALUES (?, 8, ?, ?, 'Open', 'High', ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";
        $insert = $pdo->prepare($insertSql . ($isPostgres ? ' RETURNING id' : ''));
        $insert->execute([$userId, "Abuse Report for $domain",
            "Potential abuse of $domain detected via $source (scan #$scanRunId)"
                . ($sourceCode ? ", DBL response $sourceCode" : '')
                . "; requires investigation. Evidence: $evidenceLink",
            $domain, $abuseType, "Source: $source", $evidenceLink, gmdate('Y-m-d')]);
        $ticketId = $isPostgres ? (int)$insert->fetchColumn() : (int)$pdo->lastInsertId();
        $insert->closeCursor();
        $action = $pdo->prepare('INSERT INTO abuse_actions
            (ticket_id, scan_run_id, tld_id, registrar_id, domain_name, action_type,
             actor, notes, evidence_url, action_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $action->execute([$ticketId, $scanRunId, $tldId, $clid, $domain,
            'detected', $source, 'Automated potential finding, pending review'
                . ($sourceCode ? '; DNSBL response ' . $sourceCode : ''),
            $evidenceLink, gmdate('Y-m-d H:i:s')]);
        $pdo->commit();
        $log->info("Abuse case #$ticketId created for $domain via $source.");
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function getDomainPrice($pdo, $domain_name, $tld_id, $date_add = 12, $command = 'create', $registrar_id = null, $currency = 'EUR') {
    $redis = new Redis();
    $redis->connect('127.0.0.1', 6379);

    $cacheKey = "domain_price_{$domain_name}_{$tld_id}_{$date_add}_{$command}_{$registrar_id}_{$currency}";

    // Try fetching from cache
    $cached = $redis->get($cacheKey);
    if ($cached !== false) {
        return json_decode($cached, true); // Redis stores as string, so decode
    }

    $exchangeRates = getExchangeRates();
    $baseCurrency = $exchangeRates['base_currency'] ?? 'EUR';
    $exchangeRate = requireExchangeRate($exchangeRates, $currency);

    // Check for premium pricing
    $premiumCacheKey = "premium_price_{$domain_name}_{$tld_id}";
    $premiumPrice = json_decode($redis->get($premiumCacheKey), true);

    if ($premiumPrice === null || $premiumPrice == 0) {
        $premiumPrice = fetchSingleValue(
            $pdo,
            'SELECT c.category_price 
             FROM premium_domain_pricing p
             JOIN premium_domain_categories c ON p.category_id = c.category_id
             WHERE p.domain_name = ? AND p.tld_id = ?',
            [$domain_name, $tld_id]
        );

        if (!is_null($premiumPrice) && $premiumPrice !== false) {
            $redis->setex($premiumCacheKey, 1800, json_encode($premiumPrice));
        }
    }

    if (!is_null($premiumPrice) && $premiumPrice !== false) {
        $money = convertMoney(new Money((int) ($premiumPrice * 100), new Currency($baseCurrency)), $exchangeRate, $currency);
        $result = ['type' => 'premium', 'price' => formatMoney($money)];

        $redis->setex($cacheKey, 1800, json_encode($result));
        return $result;
    }

    // Check for active promotions
    $currentDate = date('Y-m-d');
    $promoCacheKey = "promo_{$tld_id}";
    $promo = json_decode($redis->get($promoCacheKey), true);

    if ($promo === null) {
        $promo = fetchSingleRow(
            $pdo,
            "SELECT discount_percentage, discount_amount 
             FROM promotion_pricing 
             WHERE tld_id = ? 
             AND promo_type = 'full' 
             AND status = 'active' 
             AND start_date <= ? 
             AND end_date >= ?",
            [$tld_id, $currentDate, $currentDate]
        );

        if ($promo) {
            $redis->setex($promoCacheKey, 3600, json_encode($promo));
        }
    }

    // Get regular price from DB
    $priceColumn = "m" . (int) $date_add;
    $regularPriceCacheKey = "regular_price_{$tld_id}_{$command}_{$date_add}_{$registrar_id}";
    $regularPrice = json_decode($redis->get($regularPriceCacheKey), true);

    if ($regularPrice === null || $regularPrice == 0) {
        $regularPrice = fetchSingleValue(
            $pdo,
            "SELECT $priceColumn 
             FROM domain_price 
             WHERE tldid = ? AND command = ? 
             AND (registrar_id = ? OR registrar_id IS NULL) 
             ORDER BY registrar_id DESC LIMIT 1",
            [$tld_id, $command, $registrar_id]
        );

        if (!is_null($regularPrice) && $regularPrice !== false) {
            $redis->setex($regularPriceCacheKey, 1800, json_encode($regularPrice));
        }
    }

    if (!is_null($regularPrice) && $regularPrice !== false) {
        $redis->setex("regular_price_{$tld_id}_{$command}_{$registrar_id}", 1800, json_encode($regularPrice));

        $finalPrice = $regularPrice * 100; // Convert DB float to cents
        if ($promo) {
            if ($finalPrice > 0) {
                if (!empty($promo['discount_percentage'])) {
                    $discountAmount = (int) ($finalPrice * ($promo['discount_percentage'] / 100));
                } else {
                    $discountAmount = (int) ($promo['discount_amount'] * 100);
                }
                $finalPrice = max(0, $finalPrice - $discountAmount);
                $type = 'promotion';
            } else {
                $finalPrice = 0;
                $type = 'promotion';
            }
        } else {
            $type = 'regular';
        }

        $money = convertMoney(new Money($finalPrice, new Currency($baseCurrency)), $exchangeRate, $currency);
        $result = ['type' => $type, 'price' => formatMoney($money)];

        $redis->setex($cacheKey, 1800, json_encode($result));
        return $result;
    }

    return ['type' => 'not_found', 'price' => formatMoney(new Money(0, new Currency($currency)))];
}

/**
 * Debit a registrar atomically while enforcing its credit limit.
 *
 * The registry mutation and its ledger entries must use the same transaction.
 */
function debitRegistrarBalance(PDO $pdo, int $registrarId, $amount): bool {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Registrar balance changes require an active transaction');
    }

    if (!is_numeric($amount) || (float)$amount < 0) {
        throw new InvalidArgumentException('Debit amount must be a non-negative number');
    }

    if ((float)$amount === 0.0) {
        $stmt = $pdo->prepare('SELECT id FROM registrar WHERE id = :registrar_id FOR UPDATE');
        $stmt->execute([':registrar_id' => $registrarId]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $exists;
    }

    $stmt = $pdo->prepare(
        'UPDATE registrar
         SET accountBalance = accountBalance - :debit
         WHERE id = :registrar_id
           AND accountBalance + creditLimit >= :required_balance'
    );
    $stmt->execute([
        ':debit' => (string)$amount,
        ':registrar_id' => $registrarId,
        ':required_balance' => (string)$amount,
    ]);
    $debited = $stmt->rowCount() === 1;
    $stmt->closeCursor();

    return $debited;
}

/**
 * Load exchange rates from JSON file with APCu caching.
 */
function getExchangeRates() {
    $redis = new Redis();
    $redis->connect('127.0.0.1', 6379);

    $cacheKey = 'exchange_rates';

    $cached = $redis->get($cacheKey);
    if ($cached !== false) {
        return json_decode($cached, true);
    }

    $filePath = "/var/www/cp/resources/exchange_rates.json";
    $defaultRates = [
        'base_currency' => 'EUR',
        'rates' => [
            'EUR' => 1.0  // Ensure EUR always exists
        ],
        'last_updated' => date('c') // ISO 8601 timestamp
    ];

    if (!file_exists($filePath) || !is_readable($filePath)) {
        $redis->setex($cacheKey, 3600, json_encode($defaultRates)); // Cache for 1 hour
        return $defaultRates;
    }

    $json = file_get_contents($filePath);
    $data = json_decode($json, true);

    if (!isset($data['base_currency'], $data['rates']) || !is_array($data['rates'])) {
        $redis->setex($cacheKey, 3600, json_encode($defaultRates)); // Cache for 1 hour
        return $defaultRates;
    }

    // Ensure base currency exists
    if (!isset($data['rates'][$data['base_currency']])) {
        $data['rates'][$data['base_currency']] = 1.0;
    }

    $redis->setex($cacheKey, 3600, json_encode($data)); // Cache for 1 hour

    return $data;
}

function requireExchangeRate(array $exchangeRates, string $currency): float {
    $base = $exchangeRates['base_currency'] ?? 'EUR';
    $rate = $currency === $base ? 1.0 : ($exchangeRates['rates'][$currency] ?? null);
    if (!is_numeric($rate) || (float) $rate <= 0) {
        throw new \RuntimeException("No valid exchange rate for {$currency} (base {$base})");
    }
    return (float) $rate;
}

/**
 * Convert MoneyPHP object to the target currency.
 */
function convertMoney(Money $amount, float $exchangeRate, string $currency) {
    $currencies = new ISOCurrencies();
    $exchange = new FixedExchange([
        $amount->getCurrency()->getCode() => [
            $currency => (string) $exchangeRate  // Convert float to string
        ]
    ]);
    $converter = new Converter($currencies, $exchange);

    return $converter->convert($amount, new Currency($currency));
}

/**
 * Format Money object back to a string (e.g., "10.00").
 */
function formatMoney(Money $money) {
    return number_format($money->getAmount() / 100, 2, '.', '');
}

/**
 * Fetch a single value from the database using PDO.
 */
function fetchSingleValue($pdo, string $query, array $params) {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

/**
 * Fetch a single row from the database using PDO.
 */
function fetchSingleRow($pdo, string $query, array $params) {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function generateAuthInfo(): string {
    $length = 16;
    $charset = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
    $retVal = "";
    $digitCount = 0;

    // Generate initial random string
    for ($i = 0; $i < $length; $i++) {
        $randomIndex = random_int(0, strlen($charset) - 1);
        $char = $charset[$randomIndex];
        $retVal .= $char;
        if ($char >= '0' && $char <= '9') {
            $digitCount++;
        }
    }

    // Ensure there are at least two digits in the string
    while ($digitCount < 2) {
        // Replace a non-digit character at a random position with a digit
        $replacePosition = random_int(0, $length - 1);
        if (!($retVal[$replacePosition] >= '0' && $retVal[$replacePosition] <= '9')) {
            $randomDigit = random_int(0, 9); // Generate a digit from 0 to 9
            $retVal = substr_replace($retVal, (string)$randomDigit, $replacePosition, 1);
            $digitCount++;
        }
    }

    return $retVal;
}

function generateSerial($soa_type = null) {
    // Default to Type 1 if $soa_type is not set, null, or invalid
    $soa_type = $soa_type ?? 1;

    switch ($soa_type) {
        case 2: // Date-based, updates every 15 minutes
            $hour = (int) date('H');
            $segment = (int)(date('i') / 15); // 0 through 3
            $offset = $hour * 4 + $segment;   // Converts hour + quarter into a unique number
            return date('Ymd') . str_pad($offset, 2, '0', STR_PAD_LEFT);

        case 3: // Cloudflare-like serial
            $referenceTimestamp = strtotime("2020-11-01 00:00:00"); // Reference point
            $timeDifference = time() - $referenceTimestamp; // Difference in seconds
            $serial = $timeDifference + 2350000000; // Offset to ensure longer serials
            return $serial;

        case 1: // Fixed-length, second-based serial (default)
        default:
            return time();
    }
}

function getClid(PDO $db, int $registrar_id): ?string {
    $stmt = $db->prepare("SELECT clid FROM registrar WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $registrar_id, PDO::PARAM_INT);
    $stmt->execute();

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    return $result ? (string)$result['clid'] : null;
}

function getIdentifier(PDO $db, int $contact_id): ?string {
    $stmt = $db->prepare("SELECT identifier FROM contact WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $contact_id, PDO::PARAM_INT);
    $stmt->execute();

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    return $result ? (string)$result['identifier'] : null;
}

/**
 * Guess IDN script from a TLD string (".xn--..." or ".пример").
 */
function guessIdnScriptName(string $tld): string
{
    $tld = trim($tld);

    // strip leading dot
    if (str_starts_with($tld, '.')) {
        $tld = substr($tld, 1);
    }

    // If it's punycode and intl is available, decode to Unicode
    if (str_starts_with($tld, 'xn--') && function_exists('idn_to_utf8')) {
        $decoded = idn_to_utf8($tld, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($decoded) && $decoded !== '') {
            $tld = $decoded;
        }
    }

    // Remove any dots if someone passes "foo.bar"
    $label = explode('.', $tld)[0];

    // Quick range-based checks
    if (preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}]/u', $label)) {
        return 'Arab';
    }

    if (preg_match('/[\x{AC00}-\x{D7AF}]/u', $label)) {
        return 'Kore';
    }

    // Japanese: Hiragana, Katakana, CJK Unified Ideographs, iteration mark
    if (preg_match('/[\x{3040}-\x{309F}\x{30A0}-\x{30FF}\x{4E00}-\x{9FFF}\x{3005}]/u', $label)) {
        return 'Jpan';
    }

    // Cyrillic blocks (basic + supplements/extended)
    if (preg_match('/[\x{0400}-\x{04FF}\x{0500}-\x{052F}\x{2DE0}-\x{2DFF}\x{A640}-\x{A69F}]/u', $label)) {
        return 'Cyrl';
    }

    // Default fallback
    return 'Latn';
}

function runCommand(string $command): array
{
    $output = [];
    $returnVar = 0;
    exec($command . ' 2>&1', $output, $returnVar);

    return [
        'success' => $returnVar === 0,
        'output' => $output,
        'code' => $returnVar,
    ];
}

function validateZoneFile(string $dnsServer, string $zoneName, string $zonePath, $log): bool
{
    $zoneName = rtrim($zoneName, '.') . '.';
    $escapedZone = escapeshellarg($zoneName);
    $escapedPath = escapeshellarg($zonePath);

    switch ($dnsServer) {
        case 'bind':
        case 'cascade':
            $result = runCommand("named-checkzone {$escapedZone} {$escapedPath}");
            break;

        case 'knot':
            $result = runCommand("kzonecheck -o {$escapedZone} {$escapedPath}");
            break;

        default:
            $log->error("Unsupported DNS server '{$dnsServer}' for zone validation.");
            return false;
    }

    if (!$result['success']) {
        $log->error(
            "Zone validation failed for {$zoneName} using {$dnsServer}. Output: " .
            implode(' ', $result['output']) . " Code: " . $result['code']
        );
        return false;
    }

    $log->info("Zone validation passed for {$zoneName}.");
    return true;
}

function isValidnsAvailable(): bool
{
    static $available = null;

    if ($available !== null) {
        return $available;
    }

    $output = [];
    $returnVar = 0;
    exec('command -v validns 2>/dev/null', $output, $returnVar);

    $available = ($returnVar === 0 && !empty($output));
    return $available;
}

function runValidnsIfAvailable(string $zoneName, string $zonePath, $log): bool
{
    if (!isValidnsAvailable()) {
        $log->info("validns not installed, skipping validation for {$zoneName}.");
        return true; // IMPORTANT: do not block pipeline
    }

    $zoneName = rtrim($zoneName, '.') . '.';
    $escapedZone = escapeshellarg($zoneName);
    $escapedPath = escapeshellarg($zonePath);

    $output = [];
    $returnVar = 0;

    exec("validns {$escapedZone} {$escapedPath} 2>&1", $output, $returnVar);

    if ($returnVar !== 0) {
        $log->warning(
            "validns reported issues for {$zoneName}. Output: " .
            implode(" ", $output) . " Code: " . $returnVar
        );

        // do NOT fail hard initially (safer rollout)
        return true;
    }

    $log->info("validns validation passed for {$zoneName}.");
    return true;
}

function isSettingEnabled(PDO $pdo, string $name): bool
{
    $stmt = $pdo->prepare(
        'SELECT value FROM settings WHERE name = :name LIMIT 1'
    );

    $stmt->execute(['name' => $name]);

    $value = $stmt->fetchColumn();

    if ($value === false) {
        return false;
    }

    return in_array(
        strtolower(trim((string) $value)),
        ['1', 'on', 'true', 'yes', 'enabled'],
        true
    );
}

function isSecureAuthInfoTransferEnabled(PDO $pdo): bool
{
    return isSettingEnabled($pdo, 'secureAuthInfoTransfer');
}

/**
 * Render an HTML email template from automation/templates.
 *
 * Replacement keys are written without braces. Values are HTML-escaped unless
 * their key is explicitly included in $rawKeys. Raw values must be assembled
 * from trusted markup with every dynamic value escaped by the caller.
 */
function renderEmailTemplate(
    string $templateName,
    array $replacements,
    array $rawKeys = []
): string {
    $templatePath = __DIR__ . '/templates/' . basename($templateName);

    if (!is_readable($templatePath)) {
        throw new RuntimeException("Email template is not readable: {$templateName}");
    }

    $template = file_get_contents($templatePath);

    if ($template === false) {
        throw new RuntimeException("Unable to load email template: {$templateName}");
    }

    $rawKeyMap = array_fill_keys($rawKeys, true);
    $values = [];

    foreach ($replacements as $key => $value) {
        if (!preg_match('/^[a-z][a-z0-9_]*$/i', (string)$key)) {
            throw new InvalidArgumentException("Invalid email template key: {$key}");
        }

        $value = (string)$value;
        $values['{' . $key . '}'] = isset($rawKeyMap[$key])
            ? $value
            : htmlspecialchars(
                $value,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );
    }

    preg_match_all('/\{[a-z][a-z0-9_]*\}/i', $template, $matches);

    foreach (array_unique($matches[0]) as $tag) {
        if (!array_key_exists($tag, $values)) {
            throw new RuntimeException(
                "Missing replacement for email template tag: {$tag}"
            );
        }
    }

    return strtr($template, $values);
}
