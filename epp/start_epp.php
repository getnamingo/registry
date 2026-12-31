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

use Swoole\Table;
use Swoole\Timer;
use Swoole\Server;
use Namingo\Rately\Rately;
use Selective\XmlDSig\PublicKeyStore;
use Selective\XmlDSig\CryptoVerifier;
use Selective\XmlDSig\XmlSignatureVerifier;

global $c;
$c = require_once 'config.php';
$c['protect_subordinate_hosts'] = filter_var($c['protect_subordinate_hosts'] ?? false, FILTER_VALIDATE_BOOLEAN);
require_once 'src/EppWriter.php';
require_once 'src/helpers.php';
require_once 'src/allocation-token.php';
require_once 'src/epp-check.php';
require_once 'src/epp-info.php';
require_once 'src/epp-maintenance.php';
require_once 'src/epp-create.php';
require_once 'src/epp-update.php';
require_once 'src/epp-renew.php';
require_once 'src/epp-poll.php';
require_once 'src/epp-transfer.php';
require_once 'src/epp-delete.php';

$logFilePath = '/var/log/namingo/epp.log';
$log = setupLogger($logFilePath, 'EPP');

set_error_handler(function ($severity, $message, $file, $line) use ($log) {
    if (
        str_contains($message, 'PDOStatement::execute()') &&
        str_contains($message, 'Broken pipe') &&
        str_contains($file, 'PDOStatementProxy.php')
    ) {
        return true; // handled; don't log it
    }

    $log->error("PHP error [{$severity}] {$message} in {$file}:{$line}");
    return false;
});

set_exception_handler(function ($e) use ($log) {
    $log->error('Uncaught exception: ' . get_class($e) . ' | ' . $e->getMessage() .
        ' in ' . $e->getFile() . ':' . $e->getLine() .
        ' | trace: ' . $e->getTraceAsString());
});

register_shutdown_function(function () use ($log) {
    $error = error_get_last();
    if ($error !== null) {
        $log->error('PHP shutdown error: ' . print_r($error, true));
    }
});

$table = new Table(1024);
$table->column('clid', Table::TYPE_STRING, 64);
$table->column('registrar_id', Table::TYPE_INT, 8);
$table->column('logged_in', Table::TYPE_INT, 1);
$table->column('maintenance', Table::TYPE_INT, 1);
$table->column('login_services', Table::TYPE_STRING, 4096);
$table->column('fee', Table::TYPE_INT, 1);
$table->column('balance', Table::TYPE_INT, 1);
$table->create();

$permittedIPsTable = new Table(1024);
$permittedIPsTable->column('addr', Table::TYPE_STRING, 64);
$permittedIPsTable->create();

$domainTldsTable = new Table(4096);
$domainTldsTable->column('tld', Table::TYPE_STRING, 255);
$domainTldsTable->create();

$eppExtensionsTable = new Table(64);
$eppExtensionsTable->column('extension', Table::TYPE_INT, 1);
$eppExtensionsTable->create();
$data = json_decode(@file_get_contents('/opt/registry/epp/extensions.json'), true);
if (is_array($data)) {
    foreach ($data as $urn => $info) {
        if (!empty($info['enabled'])) {
            $eppExtensionsTable->set($urn, ['extension' => 1]);
        }
    }
} else {
    // fallback if file is missing or invalid
    $fallback = [
        'urn:ietf:params:xml:ns:epp:balance-0.4',
        'https://namingo.org/epp/identica-1.0',
        'urn:ietf:params:xml:ns:secDNS-1.1',
        'urn:ietf:params:xml:ns:rgp-1.0',
        'urn:ietf:params:xml:ns:launch-1.0',
        'urn:ietf:params:xml:ns:idn-1.0',
        'urn:ietf:params:xml:ns:epp:fee-1.0',
        'urn:ietf:params:xml:ns:mark-1.0',
        'urn:ietf:params:xml:ns:allocationToken-1.0',
        'urn:ietf:params:xml:ns:epp:loginSec-1.0',
        'urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0',
        'urn:ietf:params:xml:ns:epp:secure-authinfo-transfer-1.0'
    ];
    foreach ($fallback as $urn) {
        if ($urn === 'urn:ietf:params:xml:ns:epp:loginSec-1.0') continue;
        $eppExtensionsTable->set($urn, ['extension' => 1]);
    }
}

// Initialize the PDO connection pool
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
$pool = new Swoole\Database\PDOPool($pdoConfig, 16);

$transactionPool = null;
if ($c['db_type'] === 'pgsql') {
    $transactionPool = new Swoole\Database\PDOPool(
        (new Swoole\Database\PDOConfig())
            ->withDriver('pgsql')
            ->withHost($c['db_host'])
            ->withPort($c['db_port'])
            ->withDbName('registryTransaction')
            ->withUsername($c['db_username'])
            ->withPassword($c['db_password']),
        16
    );
}

$maxFrameLen = (int) ($c['epp_max_frame'] ?? (4 * 1024 * 1024));

$server = new Server(
    $c['epp_host'],
    $c['epp_port'],
    SWOOLE_PROCESS,
    (($c['epp_host'] === '::') ? SWOOLE_SOCK_TCP6 : SWOOLE_SOCK_TCP) | SWOOLE_SSL
);
$server->set([
    'enable_coroutine' => true,
    'hook_flags' => SWOOLE_HOOK_ALL,
    'log_file' => '/var/log/namingo/epp_application.log',
    'log_level' => SWOOLE_LOG_INFO,
    'worker_num' => max(2, swoole_cpu_num()),
    'pid_file' => $c['epp_pid'],
    'max_request' => 0,
    'max_conn' => 1024,
    // RFC 5734: uint32 network-order total length, including 4-byte header.
    'open_length_check' => true,
    'package_length_type' => 'N',
    'package_length_offset' => 0,
    'package_body_offset' => 0,
    'package_max_length' => $maxFrameLen,
    'reload_async' => true,
    'max_wait_time' => 60,
    'open_tcp_nodelay' => true,
    'open_tcp_keepalive' => true,
    'tcp_keepidle' => 30,
    'tcp_keepinterval' => 10,
    'tcp_keepcount' => 3,
    'tcp_defer_accept' => true,
    'tcp_fastopen' => true,
    'tcp_user_timeout' => 30000,
    //'ssl_handshake_timeout' => 15,
    'heartbeat_check_interval' => 60,
    'heartbeat_idle_time' => 120,
    'buffer_output_size' => 2 * 1024 * 1024,
    'send_yield' => true,
    //'open_ssl' => true,
    //'ssl_client_cert_depth' => 1,
    'ssl_cert_file' => $c['ssl_cert'],
    'ssl_key_file' => $c['ssl_key'],
    'ssl_verify_peer' => !empty($c['mandatory_client_ssl']),
    'ssl_verify_depth' => 3,
    'ssl_client_cert_file' => $c['ssl_client_ca'] ?? '/etc/ssl/certs/ca-certificates.crt',
    'ssl_allow_self_signed' => false,
    'ssl_protocols' => SWOOLE_SSL_TLSv1_2 | SWOOLE_SSL_TLSv1_3,
    'ssl_ciphers' => 'ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-RSA-AES256-SHA384:ECDHE-RSA-AES128-SHA256:DHE-RSA-AES256-GCM-SHA384:ECDHE+AESGCM:ECDHE+AES256:ECDHE+AES128:DHE+AES256:DHE+AES128:!aNULL:!eNULL:!EXPORT:!DES:!RC4:!3DES:!MD5:!PSK',
]);

$rateLimiter = new Rately();
$log->info('Namingo EPP server starting on ' . $c['epp_host'] . ':' . $c['epp_port']);

$server->on('Connect', function(Server $serv, int $fd) use ($log, $eppExtensionsTable, $permittedIPsTable, $pool) {
    $conn = new class($serv, $fd) {
        private $serv, $fd;
        public function __construct($serv, $fd) { $this->serv = $serv; $this->fd = $fd; }
        public function send($data) { return $this->serv->send($this->fd, $data); }
        public function close()     { return $this->serv->close($this->fd); }
        public function exportSocket() { return $this->serv->getClientInfo($this->fd); }
    };

    $info = $serv->getClientInfo($fd);
    $clientIP = isset($info['remote_ip'])
        ? (strpos($info['remote_ip'], '::ffff:') === 0
            ? substr($info['remote_ip'], 7)
            : $info['remote_ip'])
        : '';
    if (isIPv6($clientIP)) {
        $clientIP = expandIPv6($clientIP);
    }

    if (!$permittedIPsTable->exist($clientIP)) {
        $allowed = false;
        foreach ($permittedIPsTable as $row) {
            if (strpos($row['addr'], '/') !== false &&
                ipMatches($clientIP, $row['addr'])) {
                $allowed = true;
                break;
            }
        }

        if (!$allowed) {
            $log->warning("Access denied for $clientIP");
            $conn->close();
            return;
        }
    }

    $greetingDb = null;
    $greetingDbHealthy = true;
    try {
        $greetingDb = $pool->get(1.0);
        if (!$greetingDb) {
            $conn->close();
            return;
        }
        $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($greetingDb);
    } catch (\Throwable $e) {
        $greetingDbHealthy = !($e instanceof PDOException);
        $conn->close();
        return;
    } finally {
        releasePooledPdo($pool, $greetingDb, $greetingDbHealthy);
    }
    sendGreeting($conn, $eppExtensionsTable, $secureAuthInfoTransfer);
    $log->info("client #{$fd} connected from {$clientIP}");
});

$server->on('WorkerStart', function(Server $server, int $workerId) use ($pool, $permittedIPsTable, $domainTldsTable, $log) {
    if ($workerId !== 0) {
        return;
    }

    Swoole\Coroutine::create(function () use ($pool, $permittedIPsTable, $domainTldsTable, $log) {
        try {
            updatePermittedIPs($pool, $permittedIPsTable, $log);
            updateDomainTlds($pool, $domainTldsTable, $log);

            if (count($permittedIPsTable) === 0) {
                $log->warning('Permitted IPs table is empty after initial load.');
            }

            if (count($domainTldsTable) === 0) {
                $log->warning('Domain TLD table is empty after initial load.');
            }
        } catch (\Throwable $e) {
            $log->error('Initial cache load failed: ' . $e->getMessage());
        }
    });

    $refreshing = false;
    Timer::tick(300000, function() use ($pool, $permittedIPsTable, $domainTldsTable, $log, &$refreshing) {
        if ($refreshing) return;

        $refreshing = true;

        try {
            updatePermittedIPs($pool, $permittedIPsTable, $log);
            updateDomainTlds($pool, $domainTldsTable, $log);
        } catch (\Throwable $e) {
            $log->error('Cache refresh failed: ' . $e->getMessage());
        } finally {
            $refreshing = false;
        }
    });
});

$server->on('Receive', function(Server $serv, int $fd, int $reactorId, string $data) use ($table, $eppExtensionsTable, $pool, $c, $log, $permittedIPsTable, $rateLimiter, $maxFrameLen) {
    $conn = new class($serv, $fd) {
        private $serv; private $fd;
        public function __construct($serv, $fd) { $this->serv = $serv; $this->fd = $fd; }
        public function send($data) { return $this->serv->send($this->fd, $data); }
        public function close() { return $this->serv->close($this->fd); }
        public function exportSocket() { return $this->serv->getClientInfo($this->fd); }
        public function getFd(): int { return $this->fd; }
    };

    // Get the client information
    $clientInfo = $serv->getClientInfo($fd);
    $clientIP = isset($clientInfo['remote_ip'])
        ? (strpos($clientInfo['remote_ip'], '::ffff:') === 0
            ? substr($clientInfo['remote_ip'], 7)
            : $clientInfo['remote_ip'])
        : '';
    if (isIPv6($clientIP)) {
        $clientIP = expandIPv6($clientIP);
    }

    // Check if the IP is in the permitted list
    if (!$permittedIPsTable->exist($clientIP)) {
        $allowed = false;
        foreach ($permittedIPsTable as $row) {
            if (strpos($row['addr'], '/') !== false && ipMatches($clientIP, $row['addr'])) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            $log->warning('Access denied. The IP address ' . $clientIP . ' is not authorized for this service.');
            $conn->close();
            return;
        }
    }

    try {
        if (($c['rately'] == true) && ($rateLimiter->isRateLimited('epp', $clientIP, $c['limit'], $c['period']))) {
            $log->error('rate limit exceeded for ' . $clientIP);
            $conn->close();
            return;
        }
    } catch (Throwable $e) {
        $log->error('Rate limiter failure: ' . $e->getMessage());
        $conn->close();
        return;
    }

    $connId = $fd;
    // Swoole has already reconstructed exactly one EPP data unit.
    $actualLen = strlen($data);
    if ($actualLen < 5) {
        $log->warning("Invalid EPP frame length $actualLen from $clientIP (fd=$fd)");
        $conn->close();
        return;
    }

    $declaredLen = unpack('N', substr($data, 0, 4))[1];
    if ($declaredLen !== $actualLen || $declaredLen > $maxFrameLen) {
        $log->warning("Invalid EPP frame length $declaredLen from $clientIP (fd=$fd)");
        $conn->close();
        return;
    }

    $frames = [substr($data, 4)];
    $pdo = null;
    $pdoHealthy = true;

    try {
        $pdo = $pool->get(1.0);

        if (!$pdo) {
            $log->alert("PDOPool->get() returned null/false for fd={$fd} ip={$clientIP}");
            $conn->close();
            return;
        }

        foreach ($frames as $xmlData) {
            libxml_use_internal_errors(true);
            libxml_clear_errors();
            $xml = simplexml_load_string(
                $xmlData,
                'SimpleXMLElement',
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
            );
            if ($xml === false) {
                sendEppError($conn, $pdo, 2001, 'Invalid XML syntax');
                return;
            }

            $xml->registerXPathNamespace('e', 'urn:ietf:params:xml:ns:epp-1.0');
            $xml->registerXPathNamespace('xsi', 'http://www.w3.org/2001/XMLSchema-instance');
            $xml->registerXPathNamespace('domain', 'urn:ietf:params:xml:ns:domain-1.0');
            $xml->registerXPathNamespace('contact', 'urn:ietf:params:xml:ns:contact-1.0');
            $xml->registerXPathNamespace('host', 'urn:ietf:params:xml:ns:host-1.0');
            $xml->registerXPathNamespace('rgp', 'urn:ietf:params:xml:ns:rgp-1.0');
            $xml->registerXPathNamespace('secDNS', 'urn:ietf:params:xml:ns:secDNS-1.1');
            $xml->registerXPathNamespace('launch', 'urn:ietf:params:xml:ns:launch-1.0');
            $xml->registerXPathNamespace('fee', 'urn:ietf:params:xml:ns:epp:fee-1.0');
            $xml->registerXPathNamespace('mark', 'urn:ietf:params:xml:ns:mark-1.0');
            $xml->registerXPathNamespace('allocationToken', 'urn:ietf:params:xml:ns:allocationToken-1.0');
            $xml->registerXPathNamespace('loginSec', 'urn:ietf:params:xml:ns:epp:loginSec-1.0');
            $xml->registerXPathNamespace('secureAuthInfo', 'urn:ietf:params:xml:ns:epp:secure-authinfo-transfer-1.0');
            $xml->registerXPathNamespace('identica', 'https://namingo.org/epp/identica-1.0');
            $xml->registerXPathNamespace('balance', 'urn:ietf:params:xml:ns:epp:balance-0.4');

            if ($xml->getName() != 'epp') {
                sendEppError($conn, $pdo, 2001, 'Root element must be <epp>');
                return;
            }
            // The retired Funds namespace must never execute as a Balance request.
            if ($xml->xpath('//*[namespace-uri()="https://namingo.org/epp/funds-1.0"]')) {
                sendEppError($conn, $pdo, 2102, 'Namingo Funds mapping retired', (string)$xml->command->clTRID);
                return;
            }
            $balanceNodes = $xml->xpath('//*[namespace-uri()="urn:ietf:params:xml:ns:epp:balance-0.4"]') ?: [];
            if ($balanceNodes) {
                $infoNodes = $xml->xpath('/e:epp/e:command/e:info/balance:info') ?: [];
                if (count($balanceNodes) !== 1 || count($infoNodes) !== 1 ||
                    count($xml->xpath('/e:epp/e:command/e:info/*') ?: []) !== 1 ||
                    !$eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:balance-0.4') ||
                    ($infoNodes[0]->xpath('./*') ?: []) || trim((string)$infoNodes[0]) !== '') {
                    sendEppError($conn, $pdo, 2003, 'Invalid Balance info command', (string)$xml->command->clTRID);
                    return;
                }
            }

            // Do not silently accept launch commands when launch is disabled.
            $launchNodes = $xml->xpath('//*[namespace-uri()="urn:ietf:params:xml:ns:launch-1.0"]') ?: [];
            if ($launchNodes && (!$eppExtensionsTable->exist('urn:ietf:params:xml:ns:launch-1.0') ||
                $pdo->query("SELECT value FROM settings WHERE name = 'launch_phases' LIMIT 1")->fetchColumn() !== 'on')) {
                sendEppError($conn, $pdo, 2102, 'Launch extension is not supported');
                return;
            }

            // RFC 8495 only extends domain check, info, create and transfer-request.
            // Reject tokens in unsupported commands instead of silently ignoring them.
            $allocationNodes = $xml->xpath('//*[namespace-uri()="' . ALLOCATION_TOKEN_NS . '"]') ?: [];
            if ($allocationNodes) {
                $supported = (isset($xml->command->check) && isset($xml->command->check->children('urn:ietf:params:xml:ns:domain-1.0')->check))
                    || (isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:domain-1.0')->info))
                    || (isset($xml->command->create) && isset($xml->command->create->children('urn:ietf:params:xml:ns:domain-1.0')->create))
                    || (isset($xml->command->transfer) && isset($xml->command->transfer->children('urn:ietf:params:xml:ns:domain-1.0')->transfer));
                if (!$supported) {
                    sendEppError($conn, $pdo, 2102, 'Allocation token is not supported for this command');
                    return;
                }
            }

            $feeNodes = $xml->xpath('/e:epp/e:command/e:extension/*[namespace-uri()="urn:ietf:params:xml:ns:epp:fee-1.0"]') ?: [];
            if ($feeNodes && !feeExtensionNegotiated($conn)) {
                sendEppError($conn, $pdo, 2103, 'Fee extension was not negotiated at login', (string)$xml->command->clTRID);
                return;
            }

            foreach ($feeNodes as $feeNode) {
                $name = $feeNode->getName();
                $supported = ($name === 'check' && isset($xml->command->check->children('urn:ietf:params:xml:ns:domain-1.0')->check))
                    || ($name === 'create' && isset($xml->command->create->children('urn:ietf:params:xml:ns:domain-1.0')->create))
                    || ($name === 'renew' && isset($xml->command->renew->children('urn:ietf:params:xml:ns:domain-1.0')->renew))
                    || ($name === 'transfer' && isset($xml->command->transfer->children('urn:ietf:params:xml:ns:domain-1.0')->transfer));
                if (!$supported) {
                    sendEppError($conn, $pdo, 2102, 'Fee extension is not supported for this operation', (string)$xml->command->clTRID);
                    return;
                }
            }

            switch (true) {
                case isset($xml->command->login):
                {
                    $clID = (string) $xml->command->login->clID;
                    $pw = (string) $xml->command->login->pw;
                    $clTRID = (string) $xml->command->clTRID;
                    $clid = getClid($pdo, $clID);
                    if (!$clid) {
                        sendEppError($conn, $pdo, 2201, 'Unknown client identifier', $clTRID);
                        return;
                    }

                    if (!isRegistrarIPAllowed($pdo, $clid, $clientIP)) {
                        $log->warning("Login denied for registrar {$clID} from unassigned IP {$clientIP}");
                        sendEppError($conn, $pdo, 2200, 'Authentication error', $clTRID);
                        return;
                    }

                    $loginSecUri = 'urn:ietf:params:xml:ns:epp:loginSec-1.0';
                    $loginSecEnabled = $eppExtensionsTable->exist($loginSecUri);
                    $clientLoginSec = in_array($loginSecUri, array_map('strval',
                        $xml->xpath('/e:epp/e:command/e:login/e:svcs/e:svcExtension/e:extURI') ?: []), true);
                    $loginSec = $xml->xpath('/e:epp/e:command/e:extension/loginSec:loginSec')[0] ?? null;
                    if (($clientLoginSec && !$loginSecEnabled) || ($loginSec !== null && !$clientLoginSec)) {
                        sendEppError($conn, $pdo, 2103, 'Login Security extension not negotiated', $clTRID);
                        return;
                    }
                    $fields = $loginSec?->children($loginSecUri);
                    if ($loginSec !== null && !isset($fields->userAgent) && !isset($fields->pw) &&
                        !isset($fields->newPW)) {
                        sendEppError($conn, $pdo, 2003, 'Empty Login Security extension', $clTRID);
                        return;
                    }
                    if (isset($fields->userAgent) && count($fields->userAgent->children($loginSecUri)) === 0) {
                        sendEppError($conn, $pdo, 2003, 'Empty loginSec:userAgent', $clTRID);
                        return;
                    }
                    if (strlen($pw) > 16) {
                        sendEppError($conn, $pdo, 2005, 'EPP core password exceeds 16 characters', $clTRID);
                        return;
                    }
                    if ($pw === '[LOGIN-SECURITY]') {
                        if (!isset($fields->pw)) {
                            sendEppError($conn, $pdo, 2003, 'Missing loginSec:pw', $clTRID);
                            return;
                        }
                        $pw = preg_replace('/[ \t\r\n]+/', ' ', trim((string)$fields->pw, " \t\r\n"));
                        if (!preg_match('/^[\x20-\x7e]{6,255}$/D', $pw)) {
                            sendEppError($conn, $pdo, 2005, 'Invalid loginSec:pw', $clTRID);
                            return;
                        }
                    } elseif (isset($fields->pw)) {
                        sendEppError($conn, $pdo, 2005, 'loginSec:pw requires the [LOGIN-SECURITY] placeholder', $clTRID);
                        return;
                    }
                    if (isset($fields->newPW) &&
                        (string)$xml->command->login->newPW !== '[LOGIN-SECURITY]') {
                        sendEppError($conn, $pdo, 2005, 'loginSec:newPW requires the [LOGIN-SECURITY] placeholder',
                            $clTRID, '0', $loginSecEnabled && $clientLoginSec);
                        return;
                    }

                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);

                    if (!empty($c['mandatory_client_ssl'])) {
                        $fingerprint = getClientFingerprint($serv, $fd);

                        if (!$fingerprint) {
                            sendEppError($conn, $pdo, 2201, 'Client certificate authentication failed: no certificate provided', $clTRID);
                            return;
                        }

                        $storedFingerprint = getFingerprint($pdo, $clid);

                        if (!$storedFingerprint || strcasecmp($fingerprint, $storedFingerprint) !== 0) {
                            sendEppError($conn, $pdo, 2201, 'Client certificate authentication failed: incorrect certificate', $clTRID);
                            return;
                        }
                    }

                    $isPasswordChange = isset($xml->command->login->newPW);

                    if (checkLogin($pdo, $clID, $pw, $log, !$isPasswordChange)) {
                        if ($isPasswordChange) {
                            $newPW = (string) $xml->command->login->newPW;
                            if ($newPW === '[LOGIN-SECURITY]') {
                                if (!isset($fields->newPW)) {
                                    sendEppError($conn, $pdo, 2003, 'Missing loginSec:newPW',
                                        $clTRID, $trans, $loginSecEnabled && $clientLoginSec);
                                    return;
                                }
                                $newPW = preg_replace('/[ \t\r\n]+/', ' ', trim((string)$fields->newPW, " \t\r\n"));
                                $validNewPW = preg_match('/^[\x20-\x7e]{6,255}$/D', $newPW) === 1;
                            } else {
                                $validNewPW = strlen($newPW) >= 6 && strlen($newPW) <= 16;
                            }
                            if (!$validNewPW || $newPW === '[LOGIN-SECURITY]') {
                                sendEppError($conn, $pdo, 2005, 'Invalid new EPP password',
                                    $clTRID, $trans, $loginSecEnabled && $clientLoginSec);
                                return;
                            }

                            try {
                                $hashedPassword = hashEppPassword($newPW);
                                $stmt = $pdo->prepare("UPDATE registrar SET pw = :newPW WHERE clid = :clID");
                                $stmt->bindParam(':newPW', $hashedPassword);
                                $stmt->bindParam(':clID', $clID);
                                $stmt->execute();
                            } catch (\Throwable $e) {
                                $log->error('Password change DB error for ' . $clID . ': ' . $e->getMessage());
                                sendEppError($conn, $pdo, 2400, 'Password could not be changed', $clTRID);
                                break;
                            }

                            $svTRID = generateSvTRID();
                            $response = [
                                'command' => 'login',
                                'resultCode' => 1000,
                                'lang' => 'en-US',
                                'clTRID' => $clTRID,
                                'svTRID' => $svTRID,
                                'msg' => 'Password changed successfully. Session will be terminated'
                            ];

                            $epp = new EPP\EppWriter();
                            $xml = $epp->epp_writer($response);
                            updateTransaction($pdo, 'login', null, null, 1000, 'Password changed successfully. Session will be terminated', $svTRID, $xml, $trans);
                            sendEppResponse($conn, $xml);
                            $conn->close();
                            return;
                        }

                        $maintenanceUri = 'urn:ietf:params:xml:ns:epp:maintenance-1.0';
                        $loginObjUris = $xml->xpath('/e:epp/e:command/e:login/e:svcs/e:objURI') ?: [];
                        $maintenanceNegotiated = in_array($maintenanceUri, array_map('strval', $loginObjUris), true);
                        $balanceNegotiated = $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:balance-0.4') &&
                            in_array('urn:ietf:params:xml:ns:epp:balance-0.4', array_map('strval', $loginObjUris), true);
                        $loginServicesJson = '';
                        if ($eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0')) {
                            $loginServices = $xml->xpath(
                                '/e:epp/e:command/e:login/e:svcs/e:objURI | ' .
                                '/e:epp/e:command/e:login/e:svcs/e:svcExtension/e:extURI'
                            ) ?: [];
                            $loginServicesJson = json_encode(array_map('strval', $loginServices), JSON_THROW_ON_ERROR);
                            if (strlen($loginServicesJson) >= 4096) {
                                sendEppError($conn, $pdo, 2004, 'Too many login service namespaces', $clTRID, $trans);
                                return;
                            }
                        }
                        $feeUris = $xml->xpath('/e:epp/e:command/e:login/e:svcs/e:svcExtension/e:extURI') ?: [];
                        $feeNegotiated = $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:fee-1.0') &&
                            in_array('urn:ietf:params:xml:ns:epp:fee-1.0', array_map('strval', $feeUris), true);
                        $table->set($connId, [
                            'clid' => $clID,
                            'registrar_id' => $clid,
                            'logged_in' => 1,
                            'maintenance' => $maintenanceNegotiated ? 1 : 0,
                            'login_services' => $loginServicesJson,
                            'fee' => $feeNegotiated ? 1 : 0,
                            'balance' => $balanceNegotiated ? 1 : 0
                        ]);
                        $svTRID = generateSvTRID();
                        $response = [
                            'command' => 'login',
                            'resultCode' => 1000,
                            'lang' => 'en-US',
                            'clTRID' => $clTRID,
                            'svTRID' => $svTRID,
                        ];

                        $epp = new EPP\EppWriter();
                        $xml = $epp->epp_writer($response);
                        $log->info("registrar {$clID} logged in (clTRID={$clTRID})");
                        updateTransaction($pdo, 'login', null, null, 1000, 'Command completed successfully', $svTRID, $xml, $trans);
                        sendEppResponse($conn, $xml);
                    } else {
                        sendEppError($conn, $pdo, 2200, 'Authentication error', $clTRID);
                    }
                    return;
                }

                case isset($xml->command->logout):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $table->del($connId);
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    $svTRID = generateSvTRID();
                    $response = [
                        'command' => 'logout',
                        'resultCode' => 1500,
                        'lang' => 'en-US',
                        'clTRID' => $clTRID,
                        'svTRID' => $svTRID,
                    ];

                    $epp = new EPP\EppWriter();
                    $xml = $epp->epp_writer($response);
                    $log->info("registrar {$data['clid']} logged out (clTRID={$clTRID})");
                    updateTransaction($pdo, 'logout', null, null, 1500, 'Command completed successfully; ending session', $svTRID, $xml, $trans);
                    sendEppResponse($conn, $xml);
                    $conn->close();
                    return;
                }
                    
                case isset($xml->hello):
                {
                    sendGreeting($conn, $eppExtensionsTable, isSecureAuthInfoTransferEnabled($pdo));
                    return;
                }
                    
                case isset($xml->command->poll):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    $services = json_decode((string)($data['login_services'] ?? '[]'), true) ?: [];
                    $balanceNegotiated = $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:balance-0.4') &&
                        (int)($data['balance'] ?? 0) === 1;
                    $balanceUnhandled = !$balanceNegotiated &&
                        $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:balance-0.4') &&
                        $eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0') &&
                        in_array('urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0', $services, true);
                    processPoll($conn, $pdo, $xml, $data['clid'], $trans,
                        (int) $data['maintenance'] === 1 ||
                        !$eppExtensionsTable->exist('urn:ietf:params:xml:ns:epp:unhandled-namespaces-1.0'),
                        $balanceNegotiated || $balanceUnhandled, $balanceUnhandled);
                    return;
                }
              
                case isset($xml->command->check) && isset($xml->command->check->children('urn:ietf:params:xml:ns:contact-1.0')->check):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactCheck($conn, $pdo, $xml, $trans);
                    return;
                }
              
                case isset($xml->command->create) && isset($xml->command->create->children('urn:ietf:params:xml:ns:contact-1.0')->create):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactCreate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans);
                    return;
                }
              
                case isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:epp:maintenance-1.0')->info):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlData);
                    processMaintenanceInfo($conn, $pdo, $xml, $trans);
                    return;
                }

                case isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:contact-1.0')->info):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactInfo($conn, $pdo, $xml, $clid, $trans);
                    return;
                }
                    
                case isset($xml->command->update) && isset($xml->command->update->children('urn:ietf:params:xml:ns:contact-1.0')->update):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactUpdate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans);
                    return;
                }
                    
                case isset($xml->command->delete) && isset($xml->command->delete->children('urn:ietf:params:xml:ns:contact-1.0')->delete):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactDelete($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans);
                    return;
                }
                    
                case isset($xml->command->transfer) && isset($xml->command->transfer->children('urn:ietf:params:xml:ns:contact-1.0')->transfer):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    if ($c['minimum_data']) {
                        sendEppError($conn, $pdo, 2101, 'Contact commands are not supported in minimum data mode', $clTRID);
                        $conn->close();
                        break;
                    }
                    processContactTransfer($conn, $pdo, $xml, $data['clid'], $c, $trans);
                    return;
                }
                
                case isset($xml->command->check) && isset($xml->command->check->children('urn:ietf:params:xml:ns:domain-1.0')->check):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainCheck($conn, $pdo, $xml, $trans, $data['clid']);
                    return;
                }

                case isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:domain-1.0')->info):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainInfo($conn, $pdo, $xml, $clid, $trans);
                    return;
                }
                    
                case isset($xml->command->update) && isset($xml->command->update->children('urn:ietf:params:xml:ns:domain-1.0')->update):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainUpdate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans, (int)($c['dnssec_keydata_digest_type'] ?? 2), $c['protect_subordinate_hosts']);
                    return;
                }
                    
                case isset($xml->command->create) && isset($xml->command->create->children('urn:ietf:params:xml:ns:domain-1.0')->create):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainCreate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans, $c['minimum_data'], $c['ns_mode'] ?? null, (int)($c['dnssec_keydata_digest_type'] ?? 2), $c['protect_subordinate_hosts']);
                    return;
                }
                    
                case isset($xml->command->delete) && isset($xml->command->delete->children('urn:ietf:params:xml:ns:domain-1.0')->delete):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainDelete($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans);
                    return;
                }
                    
                case isset($xml->command->transfer) && isset($xml->command->transfer->children('urn:ietf:params:xml:ns:domain-1.0')->transfer):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainTransfer($conn, $pdo, $xml, $data['clid'], $c, $trans);
                    return;
                }
                    
                case isset($xml->command->check) && isset($xml->command->check->children('urn:ietf:params:xml:ns:host-1.0')->check):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processHostCheck($conn, $pdo, $xml, $trans);
                    return;
                }
                    
                case isset($xml->command->create) && isset($xml->command->create->children('urn:ietf:params:xml:ns:host-1.0')->create):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processHostCreate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans, $c['protect_subordinate_hosts']);
                    return;
                }
                    
                case isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:host-1.0')->info):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processHostInfo($conn, $pdo, $xml, $clid, $trans);
                    return;
                }
                    
                case isset($xml->command->update) && isset($xml->command->update->children('urn:ietf:params:xml:ns:host-1.0')->update):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processHostUpdate($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans, $c['protect_subordinate_hosts']);
                    return;
                }
                    
                case isset($xml->command->delete) && isset($xml->command->delete->children('urn:ietf:params:xml:ns:host-1.0')->delete):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processHostDelete($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans, $c['protect_subordinate_hosts']);
                    return;
                }
                    
                case isset($xml->command->info) && isset($xml->command->info->children('urn:ietf:params:xml:ns:epp:balance-0.4')->info):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    if (empty($data['balance'])) {
                        sendEppError($conn, $pdo, 2103, 'Balance mapping not negotiated at login', $clTRID);
                        return;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processBalanceInfo($conn, $pdo, $xml, $clid, $trans);
                    return;
                }
                    
                case isset($xml->command->renew) && isset($xml->command->renew->children('urn:ietf:params:xml:ns:domain-1.0')->renew):
                {
                    $data = $table->get($connId);
                    $clTRID = (string) $xml->command->clTRID;
                    if (!$data || $data['logged_in'] !== 1) {
                        sendEppError($conn, $pdo, 2202, 'Authorization error', $clTRID);
                        $conn->close();
                        break;
                    }
                    $clid = (int) $data['registrar_id'];
                    $xmlString = $xmlData;
                    $trans = createTransaction($pdo, $clid, $clTRID, $xmlString);
                    processDomainRenew($conn, $pdo, $xml, $data['clid'], $c['db_type'], $trans);
                    return;
                }
              
                default:
                {
                    sendEppError($conn, $pdo, 2101, 'Unimplemented command');
                    $conn->close();
                    return;
                }
            }
        }
    } catch (PDOException $e) {
        $pdoHealthy = false;

        $errorInfo = $e->errorInfo ?? [];
        $sqlState  = $errorInfo[0] ?? 'n/a';
        $driverCode = $errorInfo[1] ?? 'n/a';

        $log->alert('Database error: ' . $e->getMessage() .
            ' | code=' . $e->getCode() .
            ' | sqlstate=' . $sqlState .
            ' | driverCode=' . $driverCode .
            ' | file=' . $e->getFile() . ':' . $e->getLine());
        $log->warning('DB error; closing EPP connection so client can retry.');
        try { $conn->close(); } catch (\Throwable $closeErr) { /* ignore */ }
        return;
    } catch (Throwable $e) {
        $log->error('General Error: ' . $e->getMessage());
        try { $conn->close(); } catch (\Throwable $closeErr) { /* ignore */ }
        return;
    } finally {
        if ($pdo) {
            try {
                if ($pdo->inTransaction()) {
                    if (!$pdo->rollBack()) {
                        throw new RuntimeException('PDO rollback returned false');
                    }
                    $log->warning("Rolled back unfinished database transaction for fd={$fd}");
                }
            } catch (Throwable $cleanupError) {
                $pdoHealthy = false;
                $log->error(
                    'Failed to clean up database transaction: ' . $cleanupError->getMessage()
                );
            }

            releasePooledPdo($pool, $pdo, $pdoHealthy);
        }

        $pdo = null;
    }

});

$server->on('WorkerError', function (Server $server, int $workerId, int $workerPid, int $exitCode, int $signal) use ($log) {
    $log->error("WorkerError: id=$workerId pid=$workerPid exitCode=$exitCode signal=$signal");
});

$server->on('Close', function(Server $serv, int $fd) use ($log, $table, &$buffers) {
    $table->del($fd);
    $log->info("client #{$fd} disconnected");
});

$server->on('Shutdown', function(Server $server) use ($log) {
    $log->info('EPP server is shutting down');
});

$server->on('Start', function (Server $server) use ($log) {
    $log->info('EPP server started');

    Swoole\Process::signal(SIGINT, function() use ($server, $log) {
        $log->info('SIGINT received, shutting down...');
        $server->shutdown();
    });
});

$server->start();
