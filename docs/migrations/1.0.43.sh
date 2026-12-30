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

if [ -f "$config" ]; then
    php_bin=$(command -v "php${NAMINGO_PHP_VERSION:-8.3}" || command -v php)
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

if [ -f "$panel" ] && ! grep -Eq '^[[:space:]]*(export[[:space:]]+)?PROTECT_SUBORDINATE_HOSTS[[:space:]]*=' "$panel"; then
    printf '\nPROTECT_SUBORDINATE_HOSTS=false\n' >> "$panel"
fi

if [ -f "$panel" ] && ! grep -Eq '^[[:space:]]*(export[[:space:]]+)?STRIPE_WEBHOOK_SECRET[[:space:]]*=' "$panel"; then
    printf '\nSTRIPE_WEBHOOK_SECRET=\n' >> "$panel"
fi
