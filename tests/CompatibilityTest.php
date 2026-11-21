<?php

/**
 * Compatibility with 9.0.1 for code that EXTENDS or ADAPTS library classes.
 *
 * - subclasses of dataBase / dataBasePgsql written against 9.0.1 (Redactor is final)
 *   still load (no fatal "must be compatible"), including methods whose names
 *   the 9.1.0 internals also use (those are private in the library);
 * - a custom DatabaseInterface adapter whose error() returns an array gets the
 *   same array back in the `error` field of upsert()/upsertMany()/select(),
 *   as in 9.0.1 (no string conversion).
 *
 * No PHPUnit dependency: run directly with `php tests/CompatibilityTest.php`.
 * Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=staging');
putenv('NO_NOTIFY=1');
putenv('DB_STRICT_WRITES');
ini_set('error_log', '/dev/null');
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Logger;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;

$failures = 0;
function check(string $label, mixed $got, mixed $expected): void
{
    global $failures;
    if ($got !== $expected) {
        $failures++;
        echo "FAIL {$label}\n  expected: " . var_export($expected, true) . "\n  got:      " . var_export($got, true) . "\n";
    } else {
        echo "ok   {$label}\n";
    }
}

/** Declares a class from source in a separate process: a signature clash is a fatal error, not an exception. */
function loads(string $label, string $classSource): void
{
    $code = '<?php require ' . var_export(__DIR__ . '/../vendor/autoload.php', true) . ";\n" . $classSource . "\necho 'LOADED';";
    $file = tempnam(sys_get_temp_dir(), 'ogcompat') . '.php';
    file_put_contents($file, $code);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
    @unlink($file);
    check($label, str_contains($out, 'LOADED') ? 'loads' : trim($out), 'loads');
}

// --- subclasses written against 9.0.1 ---
loads('dataBasePgsql subclass with error(): string|array (9.0.1 signature)', <<<'PHP'
class ProjectPg extends ottimis\phplibs\dataBasePgsql {
    public function error(): string|array { return parent::error(); }
}
PHP);
loads('dataBase subclass overriding error(): string', <<<'PHP'
class ProjectMy extends ottimis\phplibs\dataBase {
    public function error(): string { return 'custom: ' . parent::error(); }
}
PHP);
loads('dataBase subclass overriding the transaction methods (9.0.1 signatures)', <<<'PHP'
class ProjectTx extends ottimis\phplibs\dataBase {
    public function startTransaction(): void { parent::startTransaction(); }
    public function commitTransaction(): void { parent::commitTransaction(); }
    public function rollbackTransaction(): void { parent::rollbackTransaction(); }
    public function query(string $sql): mysqli_result|bool { return parent::query($sql); }
}
PHP);
loads('subclasses with methods named like the 9.1.0 internals (private there)', <<<'PHP'
class ProjectNames extends ottimis\phplibs\dataBase {
    public function inTransaction(int $level = 0): string { return 'mine'; }
    public function runStatement(array $a): array { return $a; }
    protected function realBegin(string $x): int { return 1; }
    public function classifyFailure(): void {}
    public function driverErrorCodes(int $x): string { return ''; }
    public function guardQuery(): bool { return true; }
    public function lastErrorCodes(): string { return ''; }
}
class ProjectPgNames extends ottimis\phplibs\dataBasePgsql {
    public function inTransaction(): bool { return false; }
    public function realCommit(int $x): void {}
}
PHP);
// --- custom adapter with array errors: `error` field unchanged ---
final class ArrayErrorDb implements DatabaseInterface
{
    public const ERROR = ['code' => 1062, 'message' => 'duplicate', 'detail' => ['key' => 'email']];

    public function query(string $sql): mixed { return str_starts_with($sql, 'SELECT VERSION') ? false : false; }
    public function fetchassoc(mixed $result = null): array|false|null { return null; }
    public function fetcharray(mixed $result = null): false|array|null { return null; }
    public function fetchobject(mixed $result = null): object|false|null { return null; }
    public function numrows(mixed $result = null): int|string { return 0; }
    public function affectedRows(): int|string { return 0; }
    public function insert_id(): int|string { return 0; }
    public function real_escape_string(string $param): string { return $param; }
    public function error(): string|array { return self::ERROR; }
    public function startTransaction(): void {}
    public function commitTransaction(): void {}
    public function rollbackTransaction(): void {}
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return 'mysql'; }
}

$ref = new ReflectionClass(Utils::class);
$utils = $ref->newInstanceWithoutConstructor();
$ref->getProperty('dataBase')->setValue($utils, new ArrayErrorDb());
$ref->getProperty('driver')->setValue($utils, 'mysql');
$ref->getProperty('Log')->setValue($utils, Logger::getInstance());
$ref->getProperty('mysqlServer')->setValue($utils, ['rowAlias' => true, 'increment' => 1]);

$res = $utils->upsert(UPSERT_MODE::INSERT, 'users', ['email' => 'a@b.c']);
check('array error: upsert() returns the adapter array unchanged', [$res['success'], $res['error']], [0, ArrayErrorDb::ERROR]);
$res = $utils->upsertMany('users', [['email' => 'a@b.c']]);
check('array error: upsertMany() returns the adapter array unchanged', [$res['success'], $res['error']], [0, ArrayErrorDb::ERROR]);
$res = $utils->select(['select' => ['*'], 'from' => 'users']);
check('array error: select() returns the adapter array unchanged', [$res['success'], $res['error']], [false, ArrayErrorDb::ERROR]);
check('array error: dbSelect() returns false as in 9.0.1', $utils->dbSelect(['select' => ['*'], 'from' => 'users']), false);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
