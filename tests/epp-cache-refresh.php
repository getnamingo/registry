<?php
declare(strict_types=1);

/**
 * Regression test: a database failure while refreshing the EPP IP/TLD caches
 * must be logged with the logger passed in and must keep the existing cache.
 *
 * Previously the catch blocks used an undefined $log and $conn, which turned a
 * PDOException into "Call to a member function alert() on null" and hid the
 * real database error.
 *
 * Usage: php tests/epp-cache-refresh.php
 */

$source = file_get_contents(__DIR__ . '/../epp/src/helpers.php');
foreach (['releasePooledPdo', 'updatePermittedIPs', 'updateDomainTlds'] as $fn) {
    // The functions are loaded on their own so the test needs neither Swoole nor a database.
    if (!preg_match('/^function ' . $fn . '\(.*?^}/ms', $source, $m)) {
        fwrite(STDERR, "FAIL: function $fn not found\n");
        exit(1);
    }
    eval($m[0]);
}

// updateDomainTlds() type-hints Swoole\Table. Use a small stand-in when the extension is absent.
if (!class_exists('Swoole\\Table')) {
    eval('namespace Swoole; class Table extends \\ArrayObject { public function __construct(int $size = 0) { parent::__construct(); } public function set($k, array $v): bool { $this[$k] = $v; return true; } }');
}

$tldTable = new Swoole\Table(16);
if (extension_loaded('swoole')) {
    $tldTable->column('tld', Swoole\Table::TYPE_STRING, 64);
    $tldTable->create();
}
$tldTable->set('k', ['tld' => '.test']);

final class BrokenPdo
{
    public function query(string $sql): never
    {
        throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
    }
}

final class FakePool
{
    public int $returned = 0;
    public function get(?float $timeout = null): BrokenPdo { return new BrokenPdo(); }
    public int $discarded = 0;
    public function put(?object $conn): void {
        if ($conn === null) { $this->discarded++; } else { $this->returned++; }
    }
}

final class FakeLog
{
    /** @var string[] */
    public array $alerts = [];
    public function alert(string $message): void { $this->alerts[] = $message; }
}

$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    if (!$ok) { $failures++; }
};

foreach ([
    'updatePermittedIPs' => new ArrayObject(['10.0.0.1' => ['addr' => '10.0.0.1']]),
    'updateDomainTlds'   => $tldTable,
] as $fn => $table) {
    $log = new FakeLog();
    $pool = new FakePool();
    $error = null;
    try {
        $fn($pool, $table, $log);
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    $check($error === null, "$fn does not throw on a database error" . ($error ? " ($error)" : ''));
    $check(count($log->alerts) === 1 && str_contains($log->alerts[0] ?? '', 'gone away'), "$fn logs the real database error");
    $check(count($table) === 1, "$fn keeps the existing cache");
    $check($pool->returned === 0, "$fn does not return a broken connection to the pool");
    $check($pool->discarded === 1, "$fn releases the broken connection slot");
}

// Healthy borrows are returned exactly once; failed acquisitions must not be released.
$pool = new FakePool();
releasePooledPdo($pool, new stdClass());
releasePooledPdo($pool, null, false);
releasePooledPdo($pool, false, false);
$check($pool->returned === 1 && $pool->discarded === 0, 'only an acquired healthy connection is returned');

// Newer Swoole pools identify the exact connection to discard.
$pool = new class {
    public ?object $discarded = null;
    public function discard(object $conn): void { $this->discarded = $conn; }
    public function put($conn): void { throw new LogicException('Unexpected put'); }
};
$connection = new BrokenPdo();
releasePooledPdo($pool, $connection, false);
$check($pool->discarded === $connection, 'discard uses the exact borrowed connection when supported');

exit($failures === 0 ? 0 : 1);
