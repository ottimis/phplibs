<?php

/**
 * Standalone test: values of a failed query never reach the logs.
 *
 * A sentinel value is put in the data of failing upsert()/upsertMany()/
 * select()/dbSelect() calls, and the fake driver echoes it in its error
 * message (as MySQL does: "Duplicate entry '<value>' for key ..."). The
 * sentinel must not appear in:
 *  - anything handed to the Logger (note + data, spy logger);
 *  - the real Logger output (LOG_DRIVER=local → error_log file);
 *  - DbQueryException messages (strict / transaction);
 *  - slimErrorHandler's log message for driver exceptions;
 *  - Sentry events after Redactor::sentryEvent (exception value, frame vars).
 * With ENV=local the full query is allowed in the log note (checked too).
 *
 * No PHPUnit dependency: run directly with `php tests/SqlLogRedactionTest.php`.
 * Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=production');
putenv('DB_STRICT_WRITES');
putenv('NO_NOTIFY=1');
$logFile = tempnam(sys_get_temp_dir(), 'ogsqllog');
ini_set('error_log', $logFile);
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\DbQueryException;
use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Interfaces\TransactionAwareInterface;
use ottimis\phplibs\Traits\TransactionState;
use ottimis\phplibs\Logger;
use ottimis\phplibs\Redactor;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;

const SENTINEL = 'S3ntin3l-mario.rossi@example.com';
const SENTINEL_HASH = '$2y$10$S3NT1N3LhashS3NT1N3Lhash';

final class LeakyFakeDb implements DatabaseInterface, TransactionAwareInterface
{
    use TransactionState;

    public bool $returnFalse = false;
    private string $lastError = '';

    public function query(string $sql): mixed
    {
        $this->guardQuery($sql);
        if (str_contains($sql, SENTINEL)) {
            // As MySQL/PG do: the value ends up in the driver message
            $this->lastError = "Duplicate entry '" . SENTINEL . "' for key 'users.email_UNIQUE'";
            if ($this->returnFalse) {
                return false;
            }
            throw new mysqli_sql_exception($this->lastError, 1062);
        }
        $this->lastError = '';
        return true;
    }
    public function fetchassoc(mixed $result = null): array|false|null { return null; }
    public function fetcharray(mixed $result = null): false|array|null { return null; }
    public function fetchobject(mixed $result = null): object|false|null { return null; }
    public function numrows(mixed $result = null): int|string { return 0; }
    public function affectedRows(): int|string { return 1; }
    public function insert_id(): int|string { return 1; }
    public function real_escape_string(string $param): string { return str_replace("'", "\\'", $param); }
    public function error(): string|array { return $this->lastError; }
    protected function realBegin(): void {}
    protected function realCommit(): bool { return true; }
    protected function realRollback(): void {}
    public function lastErrorCodes(): array { return $this->lastError === '' ? ['', ''] : ['1062', '23000']; }
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return 'mysql'; }
}

/** Records everything handed to the logger, then forwards to the real one. */
final class SpyLogger extends Logger
{
    public array $records = [];

    public function __construct() { parent::__construct('test'); }

    public function log(string $note, ?string $code = null, $data = []) { $this->records[] = [$note, $code, $data]; return parent::log($note, $code, $data); }
    public function warning(string $note, ?string $code = null, $data = []) { $this->records[] = [$note, $code, $data]; return parent::warning($note, $code, $data); }
    public function error(string $note, ?string $code = null, $data = [], ?\Throwable $exception = null) { $this->records[] = [$note, $code, $data]; return parent::error($note, $code, $data, $exception); }
}

$ref = new ReflectionClass(Utils::class);
$spy = new SpyLogger();
$db = new LeakyFakeDb();
$utils = $ref->newInstanceWithoutConstructor();
$ref->getProperty('dataBase')->setValue($utils, $db);
$ref->getProperty('driver')->setValue($utils, 'mysql');
$ref->getProperty('Log')->setValue($utils, $spy);
$ref->getProperty('mysqlServer')->setValue($utils, ['rowAlias' => true, 'increment' => 1]);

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
function leaks(string $haystack): bool
{
    return str_contains($haystack, SENTINEL) || str_contains($haystack, SENTINEL_HASH);
}

$row = ['email' => SENTINEL, 'password_hash' => SENTINEL_HASH, 'name' => 'Mario'];

// --- failing calls, exception and false-return paths ---
foreach ([false, true] as $returnFalse) {
    $db->returnFalse = $returnFalse;
    $mode = $returnFalse ? 'false' : 'exception';
    $res = $utils->upsert(UPSERT_MODE::INSERT, 'users', $row);
    check("upsert ($mode): still fails as before", $res['success'], 0);
    $utils->upsert(UPSERT_MODE::UPDATE, 'users', $row, ['id' => 7]);
    $utils->upsertMany('users', [$row, $row]);
    if ($returnFalse) {
        $utils->select(['select' => ['*'], 'from' => 'users u', 'where' => [['field' => 'email', 'value' => SENTINEL]]]);
        $utils->dbSelect(['select' => ['*'], 'from' => 'users', 'where' => [['field' => 'email', 'value' => SENTINEL]]]);
    }
}
$db->returnFalse = false;

// strict + transaction: the exception message
putenv('DB_STRICT_WRITES=true');
try {
    $utils->upsert(UPSERT_MODE::INSERT, 'users', $row);
    $strictMessage = '';
} catch (DbQueryException $e) {
    $strictMessage = $e->getMessage() . ' ' . $e->getDriverMessage();
}
putenv('DB_STRICT_WRITES');
check('strict: exception thrown', $strictMessage !== '', true);
check('strict: exception message has no values', leaks($strictMessage), false);
check('strict: exception message has op/table/columns', str_contains($strictMessage, 'INSERT on users (email, password_hash, name) failed: [1062]'), true);

try {
    $utils->transaction(fn(Utils $u) => $u->select(['select' => ['*'], 'from' => 'users', 'where' => [['field' => 'email', 'value' => SENTINEL]]]));
    $txMessage = '';
} catch (DbQueryException $e) {
    $txMessage = $e->getMessage();
}
check('transaction: select exception has no values', $txMessage !== '' && !leaks($txMessage), true);

// --- what went to the logger ---
$dump = json_encode($spy->records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check('logger received records', count($spy->records) >= 8, true);
check('logger input (note + data) has no sentinel', leaks($dump), false);
check('logger notes carry the error codes', in_array('DBSQL', array_column($spy->records, 1), true) && in_array('DBSLC2', array_column($spy->records, 1), true), true);
check('logger keeps identifier from the driver message', str_contains($dump, "duplicate entry for key 'users.email_UNIQUE'"), true);
$out = (string)file_get_contents($logFile);
check('real Logger output (error_log) not empty', $out !== '', true);
check('real Logger output (error_log) has no sentinel', leaks($out), false);

// --- ENV=local: the full query may be logged ---
putenv('ENV=local');
$spy->records = [];
$utils->upsert(UPSERT_MODE::INSERT, 'users', $row);
check('ENV=local: raw driver message and full query in the log note', str_contains($spy->records[0][0] ?? '', 'Driver: Duplicate entry') && str_contains($spy->records[0][0] ?? '', 'Query: INSERT INTO users') && leaks($spy->records[0][0]), true);
putenv('ENV=production');

// --- slimErrorHandler message for a raw driver exception ---
$m = new ReflectionMethod(Utils::class, 'loggableExceptionMessage');
$raw = new mysqli_sql_exception("You have an error in your SQL syntax; check the manual near '" . SENTINEL . "' at line 1", 1064);
check('slimErrorHandler: mysqli message sanitized', leaks($m->invoke(null, $raw)), false);
$pdo = new PDOException("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_key\"\nDETAIL:  Key (email)=(" . SENTINEL . ") already exists.");
check('slimErrorHandler: PDO message sanitized', leaks($m->invoke(null, $pdo)), false);
check('slimErrorHandler: other exceptions untouched', $m->invoke(null, new RuntimeException('plain ' . SENTINEL)), 'plain ' . SENTINEL);

// --- Sentry before_send ---
$frame = new \Sentry\Frame('Utils::upsert', __FILE__, 1, null, null, ['sql' => 'INSERT ... ' . SENTINEL, 'ar' => $row]);
$event = \Sentry\Event::createEvent();
$event->setExceptions([
    new \Sentry\ExceptionDataBag(new RuntimeException('wrapper'), new \Sentry\Stacktrace([$frame])),
    new \Sentry\ExceptionDataBag($raw, new \Sentry\Stacktrace([clone $frame])),
]);
$event = Redactor::sentryEvent($event);
$values = array_map(static fn($b) => $b->getValue(), $event->getExceptions());
$vars = [];
foreach ($event->getExceptions() as $b) {
    foreach ($b->getStacktrace()->getFrames() as $f) {
        $vars[] = $f->getVars();
    }
}
check('sentry: chained driver exception value sanitized', leaks(implode(' ', $values)), false);
check('sentry: frame vars dropped on DB events', $vars, [[], []]);
$plain = \Sentry\Event::createEvent();
$plain->setExceptions([new \Sentry\ExceptionDataBag(new RuntimeException('x'), new \Sentry\Stacktrace([new \Sentry\Frame('f', __FILE__, 1, null, null, ['name' => 'Mario', 'password' => 'p'])]))]);
$plain = Redactor::sentryEvent($plain);
check('sentry: non-DB events keep redacted vars', $plain->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars(), ['name' => 'Mario', 'password' => '[REDACTED]']);

// --- sanitize(): allow-list on real driver messages ---
$S = SENTINEL;
$cases = [
    // MySQL / MariaDB
    ["Duplicate entry 'mario@example.com' for key 'users.email_UNIQUE'", "duplicate entry for key 'users.email_UNIQUE'"],
    ["Incorrect integer value: 'abc' for column 'age' at row 1", "incorrect value for column 'age'"],
    ["Incorrect integer value: 'abc' for column `it`.`m`.`age` at row 1", "incorrect value for column 'age'"],
    ["Data too long for column 'name' at row 1", "data too long for column 'name'"],
    ["Column 'name' cannot be null", "column 'name' cannot be null"],
    ["You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near '$S' at line 1", 'SQL syntax error'],
    ["Cannot add or update a child row: a foreign key constraint fails (`it`.`lines`, CONSTRAINT `fk_order` FOREIGN KEY (`id_order`) REFERENCES `orders` (`id`))", "foreign key constraint 'fk_order' fails (child row)"],
    // value imitating the format: the identifier is the one written last by the server
    ["Duplicate entry '$S' for key 'leak' for key 'users.email'", "duplicate entry for key 'users.email'"],
    // value with quotes, newlines and a fake suffix
    ["Duplicate entry 'a'' or \"x\"\n$S' for key 'u.e'", "duplicate entry for key 'u.e'"],
    // PostgreSQL via PDO
    ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_key\"\nDETAIL:  Key (email)=($S) already exists.", "duplicate key violates unique constraint 'users_email_key'"],
    // DETAIL continuation: value with newlines (Codex P1)
    ["SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_email_key\"\nDETAIL:  Key (email)=(line1\n$S\nline3) already exists.", "duplicate key violates unique constraint 'users_email_key'"],
    ["SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\" of relation \"users\" violates not-null constraint\nDETAIL:  Failing row contains (5, $S, null).", "null value in column 'name' of 'users' violates not-null constraint"],
    ["SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: \"$S\"\nLINE 1: SELECT * FROM users WHERE id = '$S'\n                                       ^", 'invalid input syntax for type integer'],
    // value with an inner double quote (Codex P1)
    ["SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: \"a\"\" $S\"", 'invalid input syntax for type integer'],
    ["SQLSTATE[42601]: Syntax error: 7 ERROR:  syntax error at or near \"$S\"\nLINE 1: ...", 'syntax error'],
    ["SQLSTATE[22001]: String data, right truncated: 7 ERROR:  value too long for type character varying(50)", 'value too long for type character varying(50)'],
    ["SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected\nDETAIL:  Process 1 waits for ShareLock", 'deadlock detected, transaction rolled back by the server'],
    // unknown formats: never the text, only the SQLSTATE description
    ["SQLSTATE[23514]: Check violation: 7 ERROR:  some future message with $S inside", 'check violation'],
    ["SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  weird \"$S\"", 'data exception'],
    ["Something unexpected: $S", 'database error'],
];
foreach ($cases as $i => [$in, $expected]) {
    $got = DbQueryException::sanitize($in);
    check("sanitize #$i", $got, $expected);
    check("sanitize #$i: no sentinel", leaks($got), false);
}
check('sanitize: SQLSTATE fallback from explicit code', DbQueryException::sanitize("Unknown thing '$S'", '23000', '1452'), 'integrity constraint violation');

@unlink($logFile);
echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
