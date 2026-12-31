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

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/dnssec.php';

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
use Money\Money;
use Money\Currency;
use Money\Converter;
use Money\Currencies\ISOCurrencies;
use Money\Exchange\FixedExchange;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\Guid\Guid;
use Ramsey\Uuid\Exception\UnsatisfiedDependencyException;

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
            $mail->SMTPAuth   = true;
            $mail->Username   = $config['mailer_smtp_username'];
            $mail->Password   = $config['mailer_smtp_password'];
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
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

function eppPasswordOptions(): array
{
    return [
        'memory_cost' => 64 * 1024,
        'time_cost' => 3,
        'threads' => 1,
    ];
}

function hashEppPassword(#[\SensitiveParameter] string $password): string {
    return password_hash($password, PASSWORD_ARGON2ID, eppPasswordOptions());
}

function checkLogin($db, string $clID, #[\SensitiveParameter] string $pw, Logger $log, bool $rehash = true): bool {
    $stmt = $db->prepare("SELECT pw FROM registrar WHERE clid = :username");
    $stmt->execute(['username' => $clID]);
    $hashedPassword = $stmt->fetchColumn();
    $stmt->closeCursor();

    if (!is_string($hashedPassword) || !password_verify($pw, $hashedPassword)) {
        return false;
    }

    if ($rehash && password_needs_rehash($hashedPassword, PASSWORD_ARGON2ID, eppPasswordOptions())) {
        try {
            $newHash = hashEppPassword($pw);

            $stmt = $db->prepare(
                "UPDATE registrar SET pw = :newPassword "
                . "WHERE clid = :username AND pw = :oldPassword"
            );
            $stmt->execute([
                'newPassword' => $newHash,
                'username' => $clID,
                'oldPassword' => $hashedPassword,
            ]);
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            // Authentication has succeeded.
            $log->warning('Unable to rehash EPP password', [
                'clid' => $clID,
                'exception' => $e,
            ]);
        }
    }

    return true;
}

function isSecureAuthInfo(string $authInfo): bool {
    $length = strlen($authInfo);
    if ($length > 64 || preg_match('/^[\x21-\x7e]+$/D', $authInfo) !== 1) {
        return false;
    }

    return $length >= (preg_match('/^[A-Za-z0-9]+$/D', $authInfo) === 1 ? 25 : 20);
}

function hashAuthInfo(string $authInfo): string {
    $salt = random_bytes(16);
    return 'sha256$' . bin2hex($salt) . '$' . hash('sha256', $salt . $authInfo);
}

function authInfoStorage(string $objectType): array {
    return match ($objectType) {
        'contact' => ['contact_authInfo', 'contact_id'],
        'domain' => ['domain_authInfo', 'domain_id'],
        default => throw new InvalidArgumentException('Unsupported authInfo object type'),
    };
}

function storeAuthInfo($db, string $objectType, int $objectId, ?string $authInfo): void {
    [$table, $idColumn] = authInfoStorage($objectType);

    $stmt = $db->prepare("DELETE FROM {$table} WHERE {$idColumn} = ?");
    $stmt->execute([$objectId]);

    if ($authInfo !== null && $authInfo !== '') {
        $stmt = $db->prepare("INSERT INTO {$table} ({$idColumn}, authtype, authinfo) VALUES (?, 'pw', ?)");
        $stmt->execute([$objectId, hashAuthInfo($authInfo)]);
    }
}

function authInfoMatches($db, string $objectType, int $objectId, ?string $authInfo): bool {
    if ($authInfo === null || $authInfo === '') {
        return false;
    }

    [$table, $idColumn] = authInfoStorage($objectType);
    $stmt = $db->prepare("SELECT authinfo FROM {$table} WHERE {$idColumn} = ? AND authtype = 'pw' LIMIT 1");
    $stmt->execute([$objectId]);
    $stored = $stmt->fetchColumn();
    $stmt->closeCursor();

    if (!is_string($stored) || $stored === '') {
        return false;
    }

    if (preg_match('/^sha256\$([0-9a-f]{32})\$([0-9a-f]{64})$/D', $stored, $parts) === 1) {
        $salt = hex2bin($parts[1]);
        return $salt !== false && hash_equals($parts[2], hash('sha256', $salt . $authInfo));
    }

    // Transition support for legacy clear-text values. Re-hash on first use.
    if (hash_equals($stored, $authInfo)) {
        $stmt = $db->prepare(
            "UPDATE {$table} SET authinfo = ? WHERE {$idColumn} = ? AND authtype = 'pw' AND authinfo = ?"
        );
        $stmt->execute([hashAuthInfo($authInfo), $objectId, $stored]);
        return true;
    }

    return false;
}

function redactEppSecrets(string $xml): string {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        return '[EPP frame omitted: unable to redact XML safely]';
    }

    $xpath = new DOMXPath($dom);
    $nodes = $xpath->query(
        '//*[local-name()="authInfo"]/*[local-name()="pw" or local-name()="ext"]'
        . ' | //*[local-name()="login"]/*[local-name()="pw" or local-name()="newPW"]'
        . ' | //*[local-name()="loginSec"]/*[local-name()="pw" or local-name()="newPW"]'
        . ' | //*[local-name()="allocationToken" and namespace-uri()="urn:ietf:params:xml:ns:allocationToken-1.0"]'
    );

    foreach ($nodes as $node) {
        $node->nodeValue = '[REDACTED]';
    }

    return $dom->saveXML();
}

function sendGreeting($conn, Swoole\Table $eppExtensionsTable, bool $secureAuthInfoTransfer) {
    global $c;
    $currentDateTime = new DateTime("now", new DateTimeZone("UTC"));
    $currentDate = $currentDateTime->format("Y-m-d\TH:i:s.v\Z");
    
    $extensions = [];
    foreach ($eppExtensionsTable as $urn => $row) {
        if ($urn !== 'urn:ietf:params:xml:ns:epp:secure-authinfo-transfer-1.0' &&
            $urn !== 'urn:ietf:params:xml:ns:epp:balance-0.4') {
            $extensions[] = $urn;
        }
    }
    if ($secureAuthInfoTransfer) {
        $extensions[] = 'urn:ietf:params:xml:ns:epp:secure-authinfo-transfer-1.0';
    }

    $response = [
        'command' => 'greeting',
        'svID' => $c['epp_greeting'],
        'svDate' => $currentDate,
        'version' => '1.0',
        'lang' => 'en',
        'services' => array_merge([
            'urn:ietf:params:xml:ns:domain-1.0',
            'urn:ietf:params:xml:ns:contact-1.0',
            'urn:ietf:params:xml:ns:host-1.0',
            'urn:ietf:params:xml:ns:epp:maintenance-1.0'
        ], $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:balance-0.4')
            ? ['urn:ietf:params:xml:ns:epp:balance-0.4'] : []),
        'extensions' => $extensions,
        'dcp' => [ // Data Collection Policy (optional)
            'access' => ['all'],
            'statement' => [
                'purpose' => ['admin', 'prov'],
                'recipient' => ['ours', 'public'],
                'retention' => ['stated']
            ]
        ]
    ];

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    sendEppResponse($conn, $xml);
}

/** Return one single-currency balance, using database decimal arithmetic. */
function registrarEppBalance($db, int $registrarId): ?array {
    $stmt = $db->prepare('SELECT currency,
        accountBalance AS "cashBalance", creditLimit AS "creditLine",
        (accountBalance + creditLimit) AS "balanceAvailable",
        (0 - creditLimit) AS "executionLimit",
        CASE WHEN thresholdType = \'percent\'
            THEN ROUND(creditLimit * creditThreshold / 100, 2)
            ELSE creditThreshold END AS "notificationThreshold"
        FROM registrar WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $registrarId]);
    $balance = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$balance) {
        return null;
    }
    $currency = (string)$balance['currency'];
    if (!preg_match('/^[A-Z]{3}$/D', $currency) ||
        !(new \Money\Currencies\ISOCurrencies())->contains(new \Money\Currency($currency))) {
        throw new UnexpectedValueException('Invalid ISO 4217 registrar currency');
    }
    return $balance;
}

function sendEppError($conn, $db, $code, $msg, $clTRID = "000", $trans = "0", bool $newPWError = false) {
    if ($clTRID === "000") {
        $clTRID = 'client-not-provided-' . bin2hex(random_bytes(8));
    }
    if (!isset($trans)) {
        $trans = "0";
    }
    $svTRID = generateSvTRID();
    $response = [
        'command' => 'error',
        'resultCode' => $code,
        'human_readable_message' => $msg,
        'clTRID' => $clTRID,
        'svTRID' => $svTRID,
        'lang' => 'en-US',
    ];
    if ($newPWError) {
        $response['loginSec_newPW_error'] = true;
    }

    $epp = new EPP\EppWriter();
    $xml = $epp->epp_writer($response);
    updateTransaction($db, null, null, 'error', $code, $msg, $svTRID, $xml, $trans);
    sendEppResponse($conn, $xml);
}

function applyUnhandledEppNamespaces(string $response, array $loginServices): string {
    $ns = 'urn:ietf:params:xml:ns:epp-1.0';
    $dom = new DOMDocument();
    if (!$dom->loadXML($response, LIBXML_NONET)) {
        throw new RuntimeException('Invalid EPP response XML');
    }
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('e', $ns);
    $result = $xpath->query('/e:epp/e:response/e:result')->item(0);
    if (!$result || !preg_match('/^1[0-9]{3}$/D', $result->getAttribute('code'))) {
        return $response;
    }

    $changed = false;
    foreach (['resData', 'extension'] as $name) {
        $container = $xpath->query('/e:epp/e:response/e:' . $name)->item(0);
        if (!$container) {
            continue;
        }
        foreach (iterator_to_array($container->childNodes) as $child) {
            if (!($child instanceof DOMElement) || !$child->namespaceURI ||
                in_array($child->namespaceURI, $loginServices, true)) {
                continue;
            }
            $changed = true;
            $uri = $child->namespaceURI;
            $child->setAttributeNS('http://www.w3.org/2000/xmlns/',
                $child->prefix ? 'xmlns:' . $child->prefix : 'xmlns', $uri);
            $extValue = $dom->createElementNS($ns, 'extValue');
            $value = $dom->createElementNS($ns, 'value');
            $value->appendChild($child);
            $extValue->appendChild($value);
            $reason = $dom->createElementNS($ns, 'reason');
            $reason->textContent = $uri . ' not in login services';
            $extValue->appendChild($reason);
            $result->appendChild($extValue);
        }
        if ($xpath->query('./*', $container)->length === 0) {
            $container->parentNode->removeChild($container);
        }
    }
    return $changed ? $dom->saveXML() : $response;
}

function feeExtensionNegotiated($conn): bool {
    global $table;
    if (!isset($table) || !method_exists($conn, 'getFd')) {
        return false;
    }
    $session = $table->get($conn->getFd());
    return $session && !empty($session['logged_in']) && (int)($session['fee'] ?? 0) === 1;
}

function feeOfferError($feeNode, $price, string $currency): ?array {
    $data = $feeNode->children('urn:ietf:params:xml:ns:epp:fee-1.0');
    $requestedCurrency = (string)$data->currency;
    if ($requestedCurrency !== '' && $requestedCurrency !== $currency) {
        return [2004, 'Fee currency does not match registrar currency'];
    }
    if (count($data->fee) === 0) {
        return [2003, 'Missing fee:fee'];
    }
    $offered = 0.0;
    foreach ($data->fee as $fee) {
        $value = (string)$fee;
        if (!is_numeric($value) || (float)$value < 0) {
            return [2005, 'Invalid fee:fee'];
        }
        $offered += (float)$value;
    }
    return round($offered, 2) < round((float)$price, 2)
        ? [2004, 'Provided fee is less than the registry fee'] : null;
}

function sendEppResponse($conn, $response) {
    global $table, $eppExtensionsTable;
    if (isset($table, $eppExtensionsTable) &&
        $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0') &&
        method_exists($conn, 'getFd')) {
        $session = $table->get($conn->getFd());
        if ($session && !empty($session['logged_in'])) {
            $services = json_decode($session['login_services'], true, 512, JSON_THROW_ON_ERROR);
            $response = applyUnhandledEppNamespaces($response, $services);
        }
    }
    $length = strlen($response) + 4; // Total length including the 4-byte header
    $lengthData = pack('N', $length); // Pack the length into 4 bytes

    $conn->send($lengthData . $response);
}

function generateSvTRID() {
    global $c;
    $prefix = $c['epp_prefix'];

    // Get current timestamp
    $timestamp = time();

    // Generate a random 5-character alphanumeric string
    $randomString = bin2hex(random_bytes(5));

    // Combine the prefix, timestamp, and random string to form the svTRID
    $svTRID = "{$prefix}-{$timestamp}-{$randomString}";

    return $svTRID;
}

function getRegistrarClid(Swoole\Database\PDOProxy $db, $id) {
    $stmt = $db->prepare("SELECT clid FROM registrar WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result['clid'] ?? null;  // Return the clid if found, otherwise return null
}

function getContactIdentifier(Swoole\Database\PDOProxy $db, $id) {
    $stmt = $db->prepare("SELECT identifier FROM contact WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result['identifier'] ?? null;  // Return the identifier if found, otherwise return null
}

function getHost(Swoole\Database\PDOProxy $db, $id) {
    $stmt = $db->prepare("SELECT name FROM host WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result['name'] ?? null;  // Return the name if found, otherwise return null
}

function validate_identifier($identifier) {
    if (!$identifier) {
        return 'Please provide a contact ID';
    }

    $length = strlen($identifier);

    if ($length < 3 || $length > 16) {
        return 'Identifier must be between 3 and 16 characters long';
    }

    // Updated pattern: allows letters and digits at start and end, hyphens in the middle only
    $pattern = '/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/';

    if (!preg_match($pattern, $identifier)) {
        return 'The ID must start and end with a letter or digit and can contain hyphens (-) in the middle.';
    }
}

function validate_label($domain, $pdo) {
    static $tldConfigCache = [];

    if (!$domain) {
        return 'Domain name is required';
    }

    // Ensure domain has at least one dot (.) separating labels
    if (strpos($domain, '.') === false) {
        return 'Invalid domain name format: must contain at least one dot (.)';
    }
    if ($domain[0] === '.' || substr($domain, -1) === '.') {
        return 'Cannot start or end with dot';
    }

    // Split domain into labels (subdomains, SLD, TLD)
    $labels = explode('.', $domain);

    foreach ($labels as $index => $label) {
        $len = strlen($label);

        // Stricter validation for the first label
        if ($index === 0) {
            if ($len < 2 || $len > 63) {
                return 'The domain must be between 2 and 63 characters';
            }
            
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]*[a-zA-Z0-9]$/', $label)) {
                return 'Invalid: only a-z, 0-9, hyphen';
            }
        } 
        // Basic validation for other labels
        else {
            if (!preg_match('/^[a-zA-Z0-9-]+$/', $label)) {
                return 'Each domain label must contain only letters, numbers, or hyphens';
            }
        }

        // Check if it's a Punycode label (IDN)
        if (strpos($label, 'xn--') === 0) {
            // Ensure valid Punycode structure
            if (!preg_match('/^xn--[a-zA-Z0-9-]+$/', $label)) {
                return 'Invalid Punycode format';
            }

            // Convert Punycode to UTF-8
            $decoded = idn_to_utf8($label, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($decoded === false || $decoded === '') {
                return 'Invalid Punycode conversion';
            }

            // Ensure decoded label follows normal domain rules
            if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}]$/u', $decoded)) {
                return 'IDN must start and end with a letter or number';
            }
        } else {
            // Prevent consecutive or invalid hyphen usage
            if ($label !== $labels[0] && preg_match('/\.\./', $label)) {
                return 'Domain labels cannot contain consecutive dots (..)';
            }
            if (preg_match('/^..--/', $label)) {
                return 'Domain labels cannot have double hyphens at position 3 and 4';
            }
        }
    }

    // Extract domain and TLD
    try {
        $parts = extractDomainAndTLD($domain);
    } catch (\Exception $e) {
        return 'Invalid domain name';
    }
    if (!$parts || empty($parts['domain']) || empty($parts['tld'])) {
        return 'Invalid domain name';
    }

    $tld = "." . $parts['tld'];

    // Validate domain length
    $domainLength = strlen($parts['domain']);
    if ($domainLength < 2 || $domainLength > 63) {
        return 'Domain length must be between 2 and 63 characters';
    }

    // Check if the TLD exists in the domain_tld table
    if (!array_key_exists($tld, $tldConfigCache)) {
        $stmtTLD = $pdo->prepare(
            "SELECT idn_table FROM domain_tld WHERE tld = :tld LIMIT 1"
        );
        $stmtTLD->execute(['tld' => $tld]);
        $tldConfigCache[$tld] =
            $stmtTLD->fetch(PDO::FETCH_ASSOC) ?: false;
        $stmtTLD->closeCursor();
    }

    $tldConfig = $tldConfigCache[$tld];
    if ($tldConfig === false) {
        return 'Zone is not supported';
    }

    // Prevent mixed IDN & ASCII domains
    if ((strpos($parts['domain'], 'xn--') === 0) !== (strpos($parts['tld'], 'xn--') === 0)) {
        return 'Invalid domain name: IDN (xn--) domains must have both an IDN domain and TLD.';
    }

    // IDN-specific validation (only if the domain contains Punycode)
    if (strpos($parts['domain'], 'xn--') === 0 && strpos($parts['tld'], 'xn--') === 0) {
        $label = idn_to_utf8($parts['domain'], IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        // Fetch the IDN regex for the given TLD
        $idnRegex = $tldConfig['idn_table'] ?? null;

        if (!$idnRegex) {
            return 'Failed to fetch domain IDN table';
        }

        // Check against IDN regex
        if (!preg_match($idnRegex, $label)) {
            return 'Invalid domain name format, please review registry policy about accepted labels';
        }
    }

    return null; // No errors
}

function extractDomainAndTLD($urlString) {
    global $domainTldsTable;

    $host = strtolower(trim($urlString, " .\t\n\r\0\x0B"));

    if ($host === '' || strpos($host, '.') === false) {
        throw new \Exception('Invalid domain format');
    }

    $labels = explode('.', $host);

    if (count($labels) < 2) {
        throw new \Exception('Invalid domain format');
    }

    // Start after the first label so there is always a registrable
    // domain label to the left of the registry zone.
    for ($i = 1, $count = count($labels); $i < $count; $i++) {
        $zone = '.' . implode('.', array_slice($labels, $i));
        $key = sha1($zone);

        if ($domainTldsTable->exist($key)) {
            $row = $domainTldsTable->get($key);

            // Defensive verification of hashed lookup
            if (!$row || strtolower($row['tld']) !== $zone) {
                continue;
            }

            $domain = implode('.', array_slice($labels, 0, $i));

            return [
                'domain' => $domain,
                'tld'    => ltrim($zone, '.')
            ];
        }
    }

    throw new \Exception('Unsupported registry zone');
}

function normalize_v4_address($v4) {
    // Remove leading zeros from the first octet
    $v4 = preg_replace('/^0+(\d)/', '$1', $v4);
    
    // Remove leading zeros from successive octets
    $v4 = preg_replace('/\.0+(\d)/', '.$1', $v4);

    return $v4;
}

function normalize_v6_address($v6) {
    // Upper case any alphabetics
    $v6 = strtoupper($v6);
    
    // Remove leading zeros from the first word
    $v6 = preg_replace('/^0+([\dA-F])/', '$1', $v6);
    
    // Remove leading zeros from successive words
    $v6 = preg_replace('/:0+([\dA-F])/', ':$1', $v6);
    
    // Introduce a :: if there isn't one already
    if (strpos($v6, '::') === false) {
        $v6 = preg_replace('/:0:0:/', '::', $v6);
    }

    // Remove initial zero word before a ::
    $v6 = preg_replace('/^0+::/', '::', $v6);
    
    // Remove other zero words before a ::
    $v6 = preg_replace('/(:0)+::/', '::', $v6);

    // Remove zero words following a ::
    $v6 = preg_replace('/:(:0)+/', ':', $v6);

    return $v6;
}

function createTransaction($db, $clid, $clTRID, $clTRIDframe) {
    $clTRIDframe = redactEppSecrets($clTRIDframe);

    global $c, $transactionPool;

    $transactionDb = null;
    $transactionDbHealthy = true;
    $table = 'registryTransaction.transaction_identifier';
    if ($c['db_type'] === 'pgsql') {
        $transactionDb = $transactionPool->get(1.0);
        if (!$transactionDb) {
            throw new RuntimeException('Transaction PDOPool exhausted');
        }
        $db = $transactionDb;
        $table = 'transaction_identifier';
    }

    try {
        $stmt = $db->prepare("INSERT INTO $table (registrar_id,clTRID,clTRIDframe,cldate,clmicrosecond) VALUES(?,?,?,?,?)");

        // Get date and microsecond for cl transaction
        $currentDateTime = new DateTime("now", new DateTimeZone("UTC"));
        $cldate = $currentDateTime->format("Y-m-d H:i:s.v");
        $dateForClTransaction = microtime(true);
        $clmicrosecond = sprintf("%06d", ($dateForClTransaction - floor($dateForClTransaction)) * 1000000);

        $clTRIDframe = preg_replace('/(<(?:pw|newPW|domain:pw|domain:ext|contact:pw|contact:ext)>)(.*?)(<\/(?:pw|newPW|domain:pw|domain:ext|contact:pw|contact:ext)>)/iu', '${1}*****${3}', $clTRIDframe);

        if (empty($clTRID)) {
            // If $clTRID is empty, generate a random string prefixed with "client-not-provided-"
            $clTRID = 'client-not-provided-' . bin2hex(random_bytes(8));  // Generates a 16 character hexadecimal string
        }

        if (empty($clid)) {
            // If $clid is empty, throw an exception
            throw new Exception("Malformed command received.");
        }

        if (!$stmt->execute([
            $clid,
            $clTRID,
            $clTRIDframe,
            $cldate,
            $clmicrosecond
        ])) {
            throw new Exception("Failed to execute createTransaction: " . implode(", ", $stmt->errorInfo()));
        }

        return $db->lastInsertId($c['db_type'] === 'pgsql' ? 'transaction_identifier_id_seq' : null);
    } catch (PDOException $e) {
        $transactionDbHealthy = false;
        throw $e;
    } finally {
        if ($transactionDb) {
            releasePooledPdo($transactionPool, $transactionDb, $transactionDbHealthy);
        }
    }
}

function updateTransaction($db, $cmd, $obj_type, $obj_id, $code, $msg, $svTRID, $svTRIDframe, $transaction_id) {
    $svTRIDframe = redactEppSecrets($svTRIDframe);
    global $c, $transactionPool;

    $transactionDb = null;
    $transactionDbHealthy = true;
    $table = 'registryTransaction.transaction_identifier';
    if ($c['db_type'] === 'pgsql') {
        $transactionDb = $transactionPool->get(1.0);
        if (!$transactionDb) {
            throw new RuntimeException('Transaction PDOPool exhausted');
        }
        $db = $transactionDb;
        $table = 'transaction_identifier';
    }

    try {
        $stmt = $db->prepare("UPDATE $table SET cmd = ?, obj_type = ?, obj_id = ?, code = ?, msg = ?, svTRID = ?, svTRIDframe = ?, svdate = ?, svmicrosecond = ? WHERE id = ?");

        // Get date and microsecond for sv transaction
        $currentDateTime = new DateTime("now", new DateTimeZone("UTC"));
        $svdate = $currentDateTime->format("Y-m-d H:i:s.v");
        $dateForSvTransaction = microtime(true);
        $svmicrosecond = sprintf("%06d", ($dateForSvTransaction - floor($dateForSvTransaction)) * 1000000);

        $svTRIDframe = preg_replace('/(<(?:pw|newPW|domain:pw|domain:ext|contact:pw|contact:ext)>)(.*?)(<\/(?:pw|newPW|domain:pw|domain:ext|contact:pw|contact:ext)>)/iu', '${1}*****${3}', $svTRIDframe);

        if (!$stmt->execute([
            $cmd,
            $obj_type,
            $obj_id,
            $code,
            $msg,
            $svTRID,
            $svTRIDframe,
            $svdate,
            $svmicrosecond,
            $transaction_id
        ])) {
            throw new Exception("Failed to execute updateTransaction: " . implode(", ", $stmt->errorInfo()));
        }

        return true;
    } catch (PDOException $e) {
        $transactionDbHealthy = false;
        throw $e;
    } finally {
        if ($transactionDb) {
            releasePooledPdo($transactionPool, $transactionDb, $transactionDbHealthy);
        }
    }
}

function getClid(Swoole\Database\PDOProxy $db, string $clid): ?int {
    $stmt = $db->prepare("SELECT id FROM registrar WHERE clid = :clid LIMIT 1");
    $stmt->bindParam(':clid', $clid, PDO::PARAM_STR);
    $stmt->execute();

    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    return $result ? (int)$result['id'] : null;
}

function isRegistrarIPAllowed(Swoole\Database\PDOProxy $db, int $registrarId, string $clientIP): bool {
    $clientBinary = inet_pton($clientIP);
    if ($clientBinary === false) {
        return false;
    }

    $stmt = $db->prepare(
        'SELECT addr FROM registrar_whitelist WHERE registrar_id = :registrar_id'
    );
    $stmt->bindValue(':registrar_id', $registrarId, PDO::PARAM_INT);
    $stmt->execute();
    $allowedAddresses = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    $stmt->closeCursor();

    foreach ($allowedAddresses as $allowedAddress) {
        $allowedAddress = trim((string)$allowedAddress);
        if ($allowedAddress === '') {
            continue;
        }

        if (strpos($allowedAddress, '/') !== false) {
            if (ipMatches($clientIP, $allowedAddress)) {
                return true;
            }
            continue;
        }

        $allowedBinary = inet_pton($allowedAddress);
        if ($allowedBinary !== false && $allowedBinary === $clientBinary) {
            return true;
        }
    }

    return false;
}

function getFingerprint(Swoole\Database\PDOProxy $db, int $clid): ?string {
    $stmt = $db->prepare("SELECT ssl_fingerprint FROM registrar WHERE id = :clid LIMIT 1");
    $stmt->bindParam(':clid', $clid, PDO::PARAM_INT);
    $stmt->execute();

    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    return $result ? $result['ssl_fingerprint'] : null;
}

function getClientFingerprint(\Swoole\Server $serv, int $fd): ?string {
    $info = $serv->getClientInfo($fd);
    if (empty($info['ssl_client_cert'])) {
        return null;
    }

    $cert = $info['ssl_client_cert'];
    $pem = preg_replace('/\-+BEGIN CERTIFICATE\-+|\-+END CERTIFICATE\-+|\s+/', '', $cert);
    $der = base64_decode($pem);

    return $der ? strtoupper(hash('sha256', $der)) : null;
}

/**
 * Legacy DNSKEY-to-DS helper. Preserve its return shape and error codes.
 * Request digest types 4 (SHA-384) or 6 (SM3) through the optional final argument.
 */
function dnssec_key2ds($owner, $flags, $protocol, $algorithm, $publickey, array $digestTypes = [1, 2]) {
    try {
        $ownerWire = dnssec_owner_wire($owner);
    } catch (InvalidArgumentException $e) {
        return -1;
    }
    if (!in_array($flags, [256, 257])) return -2;
    if ($protocol != 3) return -3;
    if (!in_array($algorithm, [2, 3, 5, 6, 7, 8, 10, 13, 14, 15, 16, 17, 18, 19])) return -4;
    try {
        $binary = dnssec_decode_key($publickey, (int)$algorithm);
    } catch (InvalidArgumentException $e) {
        return -5;
    }
    $rdata = pack('nCC', $flags, $protocol, $algorithm) . $binary;
    $digests = [];
    foreach ($digestTypes as $type) {
        $digests[] = ['type' => $type, 'hash' => dnssec_digest($ownerWire . $rdata, $type)];
    }
    return [
        'owner' => $owner, 'keytag' => dnssec_keytag($rdata),
        'algorithm' => $algorithm, 'digest' => $digests,
    ];
}

// Release exactly one borrowed connection, replacing it if it is unhealthy.
function releasePooledPdo($pool, $pdo, bool $healthy = true): void
{
    if (!$pdo) {
        return;
    }

    try {
        if ($healthy) {
            $pool->put($pdo);
        } elseif (method_exists($pool, 'discard')) {
            $pool->discard($pdo);
        } else {
            $pool->put(null);
        }
    } catch (\Throwable $e) {
        // A replacement may fail while the database is still offline.
        error_log('PDO pool release failed: ' . $e->getMessage());
    }
}

// Function to update the permitted IPs from the database
function updatePermittedIPs($pool, $permittedIPsTable, $log): void {
    $pdo = null;
    $pdoHealthy = true;

    try {
        $pdo = $pool->get(1.0);
        if (!$pdo) {
            throw new RuntimeException('PDOPool->get() returned null in updatePermittedIPs');
        }

        $stmt = $pdo->query("SELECT addr FROM registrar_whitelist");
        $permittedIPs = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
        $stmt->closeCursor();
    } catch (PDOException $e) {
        $pdoHealthy = false;

        $errorInfo = $e->errorInfo ?? [];
        $sqlState = $errorInfo[0] ?? 'n/a';
        $driverCode = $errorInfo[1] ?? 'n/a';

        $log->alert('Database error: ' . $e->getMessage() .
            ' | code=' . $e->getCode() .
            ' | sqlstate=' . $sqlState .
            ' | driverCode=' . $driverCode .
            ' | file=' . $e->getFile() . ':' . $e->getLine());

        return;
    } finally {
        releasePooledPdo($pool, $pdo, $pdoHealthy);

        $pdo = null;
    }

    // Clear table
    foreach ($permittedIPsTable as $key => $value) {
        $permittedIPsTable->del($key);
    }

    // Insert new values
    foreach ($permittedIPs as $ip) {
        $key = $ip;

        // normalize IPv6
        $plain = $ip;
        if (strpos($plain, '/') !== false) {
            // CIDR entry: keep as-is in addr, but normalize only the base part if it's IPv6
            [$base, $mask] = explode('/', $plain, 2);
            if (isIPv6($base)) $base = expandIPv6($base);
            $key = $base . '/' . $mask; // key for CIDR rows
            $plain = $key;
        } else {
            if (isIPv6($plain)) $plain = expandIPv6($plain);
            $key = $plain;
        }

        $permittedIPsTable->set($key, ['addr' => $ip]);
    }
}

function debitRegistrarBalance($db, int $registrarId, $amount): bool {
    if (!$db->inTransaction()) {
        throw new LogicException('Registrar balance changes require an active transaction');
    }

    if (!is_numeric($amount) || (float)$amount < 0) {
        throw new InvalidArgumentException('Debit amount must be a non-negative number');
    }

    // A zero-price operation still locks and verifies the registrar row. MySQL
    // can report zero affected rows for an UPDATE that does not change a value.
    if ((float)$amount === 0.0) {
        $stmt = $db->prepare('SELECT id FROM registrar WHERE id = :registrar_id FOR UPDATE');
        $stmt->bindValue(':registrar_id', $registrarId, PDO::PARAM_INT);
        $stmt->execute();
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $exists;
    }

    $stmt = $db->prepare(
        'UPDATE registrar
         SET accountBalance = accountBalance - :debit
         WHERE id = :registrar_id
           AND accountBalance + creditLimit >= :required_balance'
    );
    $stmt->bindValue(':debit', (string)$amount, PDO::PARAM_STR);
    $stmt->bindValue(':registrar_id', $registrarId, PDO::PARAM_INT);
    $stmt->bindValue(':required_balance', (string)$amount, PDO::PARAM_STR);
    $stmt->execute();
    $debited = $stmt->rowCount() === 1;
    $stmt->closeCursor();

    return $debited;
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

function getDomainRestorePrice($pdo, $tld_id, $registrar_id = null, $currency = 'EUR') {
    $redis = new Redis();
    $redis->connect('127.0.0.1', 6379);

    $cacheKey = "domain_restore_price_{$tld_id}_{$registrar_id}_{$currency}";

    // Try fetching from cache
    $cached = $redis->get($cacheKey);
    if ($cached !== false) {
        return json_decode($cached, true);
    }

    // Fetch exchange rates
    $exchangeRates = getExchangeRates();
    $baseCurrency = $exchangeRates['base_currency'] ?? 'EUR';
    $exchangeRate = requireExchangeRate($exchangeRates, $currency);

    // Fetch restore price from DB
    $restorePrice = fetchSingleValue(
        $pdo,
        "SELECT price 
         FROM domain_restore_price 
         WHERE tldid = ? 
         AND (registrar_id = ? OR registrar_id IS NULL) 
         ORDER BY (registrar_id IS NULL)
         LIMIT 1",
        [$tld_id, $registrar_id]
    );

    if ($restorePrice === null || $restorePrice === false) {
        return null;
    }

    // Convert to Money object for precision
    $money = convertMoney(new Money((int) ($restorePrice * 100), new Currency($baseCurrency)), $exchangeRate, $currency);

    // Format and cache the result
    $formattedPrice = formatMoney($money);
    $redis->setex($cacheKey, 1800, json_encode($formattedPrice));

    return $formattedPrice;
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

function createUuidFromId($id) {
    // Define a namespace UUID; this should be a UUID that is unique to your application
    $namespace = '123e4567-e89b-12d3-a456-426614174000';

    // Generate a UUIDv5 based on the namespace and a name (in this case, the $id)
    try {
        $uuid5 = Uuid::uuid5($namespace, (string)$id);
        return $uuid5->toString();
    } catch (UnsatisfiedDependencyException $e) {
        // Handle exception
        return null;
    }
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

function isIPv6($ip) {
    // Validate if the IP is in IPv6 format
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
}

function expandIPv6($ip) {
    if (strpos($ip, '::') !== false) {
        // Split the IP by '::'
        $parts = explode('::', $ip);
        $left = explode(':', $parts[0]);
        $right = isset($parts[1]) ? explode(':', $parts[1]) : [];

        // Calculate the number of missing groups and fill them with '0000'
        $fill = array_fill(0, 8 - (count($left) + count($right)), '0000');
        $expanded = array_merge($left, $fill, $right);
    } else {
        $expanded = explode(':', $ip);
    }

    // Ensure each block is four characters
    foreach ($expanded as &$block) {
        $block = str_pad($block, 4, '0', STR_PAD_LEFT);
    }

    return implode(':', $expanded);
}

function validateLocField($input, $minLength = 5, $maxLength = 255) {
    // Normalize input to NFC form
    $input = normalizer_normalize($input, Normalizer::FORM_C);

    // Remove control characters to prevent hidden injections
    $input = preg_replace('/[\p{C}]/u', '', $input);

    // Define a general regex pattern to match Unicode letters, numbers, punctuation, and spaces
    $locRegex = '/^[\p{L}\p{N}\p{P}\p{Zs}\-\/&.,]+$/u';

    // Check length constraints and regex pattern
    return mb_strlen($input) >= $minLength &&
           mb_strlen($input) <= $maxLength &&
           preg_match($locRegex, $input);
}

/**
 * Validates a hostname or domain name.
 *
 * @param bool $allowLegacy Allow looking up or removing existing Unicode hosts.
 */
function validateHostName(string $hostName, bool $allowLegacy = false): bool
{
    if ($hostName === '' || (!$allowLegacy && preg_match('/[^a-zA-Z0-9.-]/', $hostName))) {
        return false;
    }

    $asciiHostName = idn_to_ascii($hostName, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    if ($asciiHostName === false) {
        return false; // Invalid IDN format
    }

    // Ensure length is under 254 characters
    if (strlen($asciiHostName) >= 254) {
        return false;
    }

    // Validate using filter_var for Punycode
    if (!filter_var($asciiHostName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        return false;
    }

    // Optional: regex for stricter validation (on Punycode format)
    return preg_match(
        '/^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z0-9-]{2,}$/D',
        $asciiHostName
    );
}

function ipMatches($ip, $cidr) {
    if (strpos($cidr, '/') === false) {
        return false; // invalid CIDR
    }

    list($subnet, $mask) = explode('/', $cidr);
    $ipBin = inet_pton($ip);
    $subnetBin = inet_pton($subnet);

    if ($ipBin === false || $subnetBin === false) {
        return false; // invalid IP
    }

    if (strlen($ipBin) !== strlen($subnetBin)) {
        return false; // address families must match
    }

    $ipLen = strlen($ipBin) * 8; // 32 for IPv4, 128 for IPv6

    if (!is_numeric($mask) || $mask < 0 || $mask > $ipLen) {
        return false; // invalid mask
    }

    $maskBin = str_repeat("f", intval($mask / 4));
    if ($mask % 4) {
        $bits = $mask % 4;
        $maskBin .= dechex(bindec(str_repeat('1', $bits) . str_repeat('0', 4 - $bits)));
    }
    $maskBin = str_pad($maskBin, $ipLen / 4, '0'); // pad to full length
    $maskBin = pack("H*", $maskBin);

    return ($ipBin & $maskBin) === ($subnetBin & $maskBin);
}

function normalizeDatetime($input) {
    if ($input instanceof DateTime) {
        return $input->format('Y-m-d H:i:s.v');
    }

    if ($input === null) {
        return null;
    }

    $dt = DateTime::createFromFormat('Y-m-d\TH:i:s.v\Z', $input);
    return $dt ? $dt->format('Y-m-d H:i:s.v') : null;
}

function validateTcnId(string $domain, string $noticeId, string $notAfterUtc): bool
{
    // Ensure ID is at least 9 chars (8 for checksum + 1 for notice number)
    if (strlen($noticeId) < 9) return false;

    $tcnChecksum = substr($noticeId, 0, 8); // First 8 hex chars
    $noticeNumber = substr($noticeId, 8);   // Rest is TMDB Notice Identifier

    // Validate numeric part
    if (!ctype_digit($noticeNumber)) return false;

    // Convert domain to ASCII and get leftmost label
    $asciiDomain = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
    $leftmostLabel = explode('.', $asciiDomain)[0];

    // Convert notAfter to Unix time
    $notAfterTimestamp = strtotime($notAfterUtc);
    if ($notAfterTimestamp === false) return false;

    // Build the checksum input string
    $input = $leftmostLabel . $notAfterTimestamp . $noticeNumber;

    // Compute CRC32 as unsigned int, then format as 8-digit lowercase hex
    $crc32 = hash('crc32b', $input);
    $crc32Hex = str_pad(strtolower($crc32), 8, '0', STR_PAD_LEFT);

    // Compare
    return hash_equals($tcnChecksum, $crc32Hex);
}

function hasLockedHostParent($db, array $hostNames, bool $newOnly = false): bool
{
    if (!$hostNames) {
        return false;
    }

    $tlds = $db->query('SELECT tld FROM domain_tld')->fetchAll(PDO::FETCH_COLUMN);
    $sql = "SELECT 1 FROM domain d JOIN domain_status s ON s.domain_id = d.id
            WHERE d.name = ? AND s.status = 'serverUpdateProhibited'";
    if ($newOnly) {
        // Referencing an existing nameserver does not change the host.
        $sql .= " AND NOT EXISTS (SELECT 1 FROM host WHERE name = ?)";
    }

    foreach ($hostNames as $hostName) {
        $name = (string)$hostName;
        $parent = extractDomainFromHost($name, $tlds);
        if ($parent === null || strtolower(rtrim($name, '.')) === $parent) {
            continue;
        }
        $params = $newOnly ? [$parent, $name] : [$parent];
        if (fetchSingleValue($db, $sql, $params)) {
            return true;
        }
    }
    return false;
}

function extractDomainFromHost(string $hostname, array $tlds): ?string
{
    $hostname = strtolower(trim($hostname, " .\t\n\r\0\x0B"));
    $labels = array_values(array_filter(explode('.', $hostname), fn($x) => $x !== ''));
    if (count($labels) < 2) {
        return null;
    }

    $best = null;
    $bestTldLabels = -1;

    foreach ($tlds as $tld) {
        $tld = strtolower(ltrim(trim($tld), '.'));
        if ($tld === '') continue;

        $tldLabels = explode('.', $tld);
        $k = count($tldLabels);                 // labels in TLD
        $need = $k + 1;                         // registrable domain = 1 label + TLD labels

        if (count($labels) < $need) {
            continue;
        }

        // Does hostname end with this TLD?
        $suffix = array_slice($labels, -$k);
        if ($suffix === $tldLabels) {
            // candidate superordinate = last (k+1) labels
            $candidate = implode('.', array_slice($labels, -$need));

            // pick the most specific TLD (largest k)
            if ($k > $bestTldLabels) {
                $bestTldLabels = $k;
                $best = $candidate;
            }
        }
    }

    return $best; // null if not under our TLD list
}

function dns_name_to_wire(string $fqdn): string
{
    $fqdn = strtolower($fqdn);
    if ($fqdn === '.') return "\x00";
    if (substr($fqdn, -1) !== '.') $fqdn .= '.';

    $labels = explode('.', rtrim($fqdn, '.'));
    $wire = '';
    foreach ($labels as $label) {
        $len = strlen($label);
        if ($len < 1 || $len > 63) {
            throw new InvalidArgumentException('Invalid owner name label length.');
        }
        $wire .= chr($len) . $label;
    }
    return $wire . "\x00";
}

function dnskey_rdata_keytag(string $dnskeyRdata): int
{
    $ac = 0;
    $len = strlen($dnskeyRdata);
    for ($i = 0; $i < $len; $i++) {
        $b = ord($dnskeyRdata[$i]);
        $ac += ($i & 1) ? $b : ($b << 8);
    }
    $ac += ($ac >> 16) & 0xFFFF;
    return $ac & 0xFFFF;
}

function isSettingEnabled($pdo, string $name): bool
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

function isSecureAuthInfoTransferEnabled($pdo): bool
{
    return isSettingEnabled($pdo, 'secureAuthInfoTransfer');
}

function updateDomainTlds($pool, Swoole\Table $domainTldsTable, $log): void
{
    $pdo = null;
    $pdoHealthy = true;

    try {
        $pdo = $pool->get(1.0);
        if (!$pdo) {
            throw new RuntimeException('PDOPool->get() returned null in updateDomainTlds');
        }
        $stmt = $pdo->query("SELECT tld FROM domain_tld");
        $seen = [];

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $tld = strtolower(trim($row['tld']));

            if ($tld === '') {
                continue;
            }

            // Ensure canonical leading dot
            if ($tld[0] !== '.') {
                $tld = '.' . $tld;
            }

            $key = sha1($tld);
            $seen[$key] = true;

            $domainTldsTable->set($key, [
                'tld' => $tld
            ]);
        }

        $stmt->closeCursor();

        // Remove zones which no longer exist in DB
        foreach ($domainTldsTable as $key => $row) {
            if (!isset($seen[$key])) {
                $domainTldsTable->del($key);
            }
        }
    } catch (PDOException $e) {
        $pdoHealthy = false;

        $errorInfo = $e->errorInfo ?? [];
        $sqlState = $errorInfo[0] ?? 'n/a';
        $driverCode = $errorInfo[1] ?? 'n/a';

        $log->alert('Database error: ' . $e->getMessage() .
            ' | code=' . $e->getCode() .
            ' | sqlstate=' . $sqlState .
            ' | driverCode=' . $driverCode .
            ' | file=' . $e->getFile() . ':' . $e->getLine());

        return;
    } finally {
        releasePooledPdo($pool, $pdo, $pdoHealthy);

        $pdo = null;
    }
}
