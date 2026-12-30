#!/bin/sh
set -eu

case "${1:-}" in
    pre|reporting) exit 0 ;;
    post) ;;
    *) echo "Usage: $0 {pre|post|reporting}" >&2; exit 2 ;;
esac

# Docker renders the configuration from the deployment environment.
[ "${NAMINGO_DEPLOYMENT:-}" != docker ] || exit 0

config="${NAMINGO_INSTALL_DIR:-/opt/registry}/epp/config.php"
panel="${NAMINGO_CP_DIR:-/var/www/cp}/.env"

if [ -f "$config" ] || [ -f "$panel" ]; then
    php_bin=$(command -v "php${NAMINGO_PHP_VERSION:-8.3}" || command -v php)
fi

if [ -f "$config" ]; then
    "$php_bin" /dev/stdin "$config" <<'PHP'
<?php
$path = $argv[1];
$config = file_get_contents($path);
if ($config === false) {
    throw new RuntimeException('Cannot read EPP configuration');
}
if (preg_match('/(?:^|[\[,\(])\s*[\x27"]protect_subordinate_hosts[\x27"]\s*=>/m', $config)) {
    exit(0);
}
$updated = preg_replace(
    '/^((?:<\?php\s+)?[ \t]*return\s*(?:\[|array\s*\())/mi',
    "$1\n    'protect_subordinate_hosts' => false,",
    $config,
    1,
    $count
);
if ($updated === null || $count !== 1) {
    throw new RuntimeException('Cannot locate the EPP configuration array');
}
token_get_all($updated, TOKEN_PARSE);
if (file_put_contents($path, $updated, LOCK_EX) !== strlen($updated)) {
    throw new RuntimeException('Cannot update EPP configuration');
}
PHP
fi

if [ -f "$panel" ]; then
    "$php_bin" /dev/stdin "$panel" <<'PHP'
<?php
$path = $argv[1];
$env = file_get_contents($path);
if ($env === false) {
    throw new RuntimeException('Cannot read control panel configuration');
}

$updated = $env;
$samples = [
    'STRIPE_SECRET_KEY' => 'stripe-secret-key',
    'STRIPE_PUBLISHABLE_KEY' => 'stripe-publishable-key',
    'REVOLUT_SECRET_KEY' => 'sk_your_sandbox_secret_key',
    'REVOLUT_PUBLIC_KEY' => 'pk_your_sandbox_public_key',
    'LIQPAY_PUBLIC_KEY' => 'liqpay-public-key',
    'LIQPAY_PRIVATE_KEY' => 'liqpay-private-key',
    'PLATA_TOKEN' => 'plata-token',
    'ADYEN_API_KEY' => 'adyen-api-key',
    'ADYEN_BASIC_AUTH_USER' => 'adyen-basic-auth-user',
    'ADYEN_BASIC_AUTH_PASS' => 'adyen-basic-auth-pass',
    'ADYEN_HMAC_KEY' => 'adyen-hmac-key',
    'NOW_API_KEY' => 'now-api-key',
    'NICKY_API_KEY' => 'nicky-api-key',
];
foreach ($samples as $key => $value) {
    // Match only the original value for this key, with or without quotes.
    $updated = preg_replace(
        '/^([ \t]*(?:export[ \t]+)?' . $key . '[ \t]*=[ \t]*)([\x27"]?)' . $value . '\2(?=[ \t]*\r?$|[ \t]+#)/m',
        '$1',
        $updated
    ) ?? throw new RuntimeException('Cannot match sample payment credentials');
}
foreach (['PROTECT_SUBORDINATE_HOSTS' => 'false', 'STRIPE_WEBHOOK_SECRET' => ''] as $key => $default) {
    if (!preg_match('/^[ \t]*(?:export[ \t]+)?' . $key . '[ \t]*=/m', $updated)) {
        $updated .= "\n$key=$default\n";
    }
}
if ($updated !== $env && file_put_contents($path, $updated, LOCK_EX) !== strlen($updated)) {
    throw new RuntimeException('Cannot update control panel configuration');
}
PHP
fi
