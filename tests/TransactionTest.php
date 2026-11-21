<?php

/**
 * Standalone test for Utils::transaction(), DbQueryException and
 * DB_STRICT_WRITES, without a database: a fake DatabaseInterface simulates
 * BEGIN/COMMIT/ROLLBACK and fails the queries that contain a marker.
 *
 * Real MySQL/PostgreSQL: tests/TransactionIntegrationTest.php.
 *
 * No PHPUnit dependency: run directly with `php tests/TransactionTest.php`.
 * Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=staging');
putenv('DB_STRICT_WRITES');
ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'test.local';
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\DbQueryException;
use ottimis\phplibs\Interfaces\DatabaseInterface;
use ottimis\phplibs\Logger;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;

/** Fails every query containing FAIL; "fail mode" exception (default PHP 8.1+) or false. */
final class TxFakeDb implements DatabaseInterface
{
    public array $committed = [];
    public array $pending = [];
    public bool $inTx = false;
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public bool $returnFalse = false;
    private string $lastError = '';

    public function query(string $sql): mixed
    {
        if (str_contains($sql, 'FAIL')) {
            $this->lastError = "Duplicate entry 'FAIL-value' for key 'items.code'";
            if ($this->returnFalse) {
                return false;
            }
            throw new mysqli_sql_exception($this->lastError, 1062);
        }
        $this->lastError = '';
        if ($this->inTx) {
            $this->pending[] = $sql;
        } else {
            $this->committed[] = $sql;
        }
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
    public function startTransaction(): void
    {
        $this->begins++;
        // MySQL: BEGIN con una transazione aperta fa commit implicito
        if ($this->inTx) {
            $this->committed = array_merge($this->committed, $this->pending);
            $this->pending = [];
        }
        $this->inTx = true;
    }
    public function commitTransaction(): void
    {
        $this->commits++;
        $this->committed = array_merge($this->committed, $this->pending);
        $this->pending = [];
        $this->inTx = false;
    }
    public function rollbackTransaction(): void
    {
        $this->rollbacks++;
        $this->pending = [];
        $this->inTx = false;
    }
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return 'mysql'; }
}

$ref = new ReflectionClass(Utils::class);
function txUtils(ReflectionClass $ref, TxFakeDb $db): Utils
{
    $utils = $ref->newInstanceWithoutConstructor();
    $ref->getProperty('dataBase')->setValue($utils, $db);
    $ref->getProperty('driver')->setValue($utils, 'mysql');
    $ref->getProperty('Log')->setValue($utils, Logger::getInstance());
    return $utils;
}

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
function caught(callable $fn): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e;
    }
    return null;
}

// --- 1. seconda scrittura fallita: rollback anche della prima ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'FAIL']);
}));
check('second write fails: DbQueryException', $e instanceof DbQueryException, true);
check('second write fails: operation', $e?->getOperation(), 'INSERT');
check('second write fails: table', $e?->getTable(), 'items');
check('second write fails: columns', $e?->getColumns(), ['code']);
check('second write fails: driver code', $e?->getDriverCode(), '1062');
check('second write fails: no previous', $e?->getPrevious(), null);
check('second write fails: no value in message', str_contains((string)$e?->getMessage(), 'FAIL-value'), false);
check('second write fails: identifier kept', str_contains((string)$e?->getMessage(), "for key 'items.code'"), true);
check('second write fails: nothing committed', $db->committed, []);
check('second write fails: 1 BEGIN / 0 COMMIT / 1 ROLLBACK', [$db->begins, $db->commits, $db->rollbacks], [1, 0, 1]);

// --- 2. success: commit, return value ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$ret = $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    return 'done';
});
check('success: return value', $ret, 'done');
check('success: committed', count($db->committed), 1);
check('success: 1 BEGIN / 1 COMMIT / 0 ROLLBACK', [$db->begins, $db->commits, $db->rollbacks], [1, 1, 0]);

// --- 3. nested transaction with inner exception, caught by the outer fn ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    try {
        $u->transaction(function (Utils $u) {
            $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'B1']);
            throw new RuntimeException('business rule');
        });
    } catch (RuntimeException) {
        // the outer goes on as if nothing happened
    }
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'C1']);
    return 'outer';
}));
check('nested inner exception: outer throws', $e instanceof DbQueryException, true);
check('nested inner exception: operation COMMIT', $e?->getOperation(), 'COMMIT');
check('nested inner exception: nothing committed', $db->committed, []);
check('nested inner exception: 1 BEGIN / 0 COMMIT / 1 ROLLBACK', [$db->begins, $db->commits, $db->rollbacks], [1, 0, 1]);

// --- 4. nested success, inner via ANOTHER Utils instance on the same connection ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$other = txUtils($ref, $db);
$ret = $u->transaction(function (Utils $u) use ($other) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    return $other->transaction(function (Utils $o) {
        $o->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'B1']);
        return 'inner';
    });
});
check('nested ok: inner value returned', $ret, 'inner');
check('nested ok: single BEGIN, single COMMIT', [$db->begins, $db->commits, $db->rollbacks], [1, 1, 0]);
check('nested ok: both committed', count($db->committed), 2);

// --- 5. legacy start/commit inside transaction(): join, no implicit commit ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    $u->startTransaction();                       // legacy service
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'B1']);
    $u->commitTransaction();
    throw new LogicException('later failure');
}));
check('legacy join: original exception rethrown', $e instanceof LogicException, true);
check('legacy join: legacy commit did not commit', $db->committed, []);
check('legacy join: no extra BEGIN/COMMIT', [$db->begins, $db->commits, $db->rollbacks], [1, 0, 1]);

// --- 6. legacy rollback inside transaction(): outer rolls back and throws ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    $u->startTransaction();
    $u->rollbackTransaction();                    // legacy service gives up
    return 'ignored';
}));
check('legacy rollback: outer throws COMMIT', $e instanceof DbQueryException && $e->getOperation() === 'COMMIT', true);
check('legacy rollback: nothing committed', $db->committed, []);

// --- 7. failed query caught inside fn still dooms the transaction ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    try {
        $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'FAIL']);
    } catch (DbQueryException) {
    }
    return 'swallowed';
}));
check('swallowed failure: still rolled back', $e instanceof DbQueryException && $e->getOperation() === 'COMMIT', true);
check('swallowed failure: nothing committed', $db->committed, []);

// --- 8. upsertMany and select inside transaction() throw ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsertMany('items', [['code' => 'FAIL'], ['code' => 'x']], false, ['code'])));
check('upsertMany in tx: throws UPSERT_MANY', $e instanceof DbQueryException ? $e->getOperation() : null, 'UPSERT_MANY');
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsertMany('items', [['code' => 'a'], ['name' => 'b']])));
check('upsertMany in tx: column mismatch throws', $e instanceof DbQueryException, true);
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->select(['select' => ['*'], 'from' => 'items i', 'where' => [['field' => 'code', 'value' => 'FAIL']]])));
check('select in tx (exception): throws SELECT on items', $e instanceof DbQueryException ? [$e->getOperation(), $e->getTable()] : null, ['SELECT', 'items']);
$db = new TxFakeDb();
$db->returnFalse = true;
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->select(['select' => ['*'], 'from' => 'items', 'where' => [['field' => 'code', 'value' => 'FAIL']]])));
check('select in tx (false, report off): throws', $e instanceof DbQueryException, true);
check('select in tx (false): rolled back', [$db->commits, $db->rollbacks], [0, 1]);

// --- 9. outside transaction(), no flag: unchanged ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$res = $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'FAIL']);
check('no tx: upsert does not throw', $res['success'], 0);
check('no tx: error is the raw driver message', $res['error'], "Duplicate entry 'FAIL-value' for key 'items.code'");
check('no tx: sql still returned', str_starts_with($res['sql'], 'INSERT INTO items'), true);
check('no tx: return keys unchanged', array_keys($res), ['sql', 'success', 'error']);
$db->returnFalse = true;
$res = $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'FAIL'], ['id' => 1]);
check('no tx (false): upsert success 0', [$res['success'], $res['error']], [0, "Duplicate entry 'FAIL-value' for key 'items.code'"]);
$db->returnFalse = false;
$res = $u->upsertMany('items', [['code' => 'FAIL']]);
check('no tx: upsertMany unchanged', [$res['success'], $res['failedChunk'], $res['error']], [0, 0, "Duplicate entry 'FAIL-value' for key 'items.code'"]);
$e = caught(fn() => $u->select(['select' => ['*'], 'from' => 'items', 'where' => [['field' => 'code', 'value' => 'FAIL']]]));
check('no tx: select driver exception still propagates raw', $e instanceof mysqli_sql_exception, true);
$db->returnFalse = true;
$res = $u->select(['select' => ['*'], 'from' => 'items', 'where' => [['field' => 'code', 'value' => 'FAIL']]]);
check('no tx (false): select returns success false', [$res['success'], $res['error']], [false, "Duplicate entry 'FAIL-value' for key 'items.code'"]);
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
$u->commitTransaction();
check('no tx: legacy start/commit unchanged', [$db->begins, $db->commits, count($db->committed)], [1, 1, 1]);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A2']);
$u->rollbackTransaction();
check('no tx: legacy rollback unchanged', [$db->rollbacks, count($db->committed)], [1, 1]);

// --- 10. DB_STRICT_WRITES ---
putenv('DB_STRICT_WRITES=true');
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'FAIL']));
check('strict: upsert throws outside tx', $e instanceof DbQueryException, true);
$e = caught(fn() => $u->upsertMany('items', [['code' => 'FAIL']]));
check('strict: upsertMany throws outside tx', $e instanceof DbQueryException, true);
$db->returnFalse = true;
$e = caught(fn() => $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'FAIL'], ['id' => 1]));
check('strict: upsert (false) throws', $e instanceof DbQueryException ? $e->getOperation() : null, 'UPDATE');
$res = $u->select(['select' => ['*'], 'from' => 'items', 'where' => [['field' => 'code', 'value' => 'FAIL']]]);
check('strict: select (reads) unchanged', $res['success'], false);
$res = $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'ok']);
check('strict: successful write unchanged', $res['success'], 1);
putenv('DB_STRICT_WRITES');

echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
