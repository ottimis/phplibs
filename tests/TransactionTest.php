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
use ottimis\phplibs\Interfaces\TransactionAwareInterface;
use ottimis\phplibs\Traits\TransactionState;
use ottimis\phplibs\schemas\TX_FAILURE;
use ottimis\phplibs\Logger;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;

/**
 * Fake MySQL connection using the same TransactionState trait as the real
 * drivers. Simulates InnoDB: BEGIN inside an open transaction commits it
 * implicitly; a DEADLOCK query rolls the whole transaction back server-side
 * (later statements run in autocommit). Queries containing FAIL fail with a
 * duplicate-key error (exception, or false with $returnFalse).
 */
final class TxFakeDb implements DatabaseInterface, TransactionAwareInterface
{
    use TransactionState;

    public array $committed = [];
    public array $pending = [];
    public bool $inTx = false;
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $queries = 0;
    public bool $returnFalse = false;
    public bool $commitFails = false;
    private string $lastError = '';
    private string $lastErrno = '';
    private string $lastState = '';

    public function query(string $sql): mixed
    {
        // same execution path as the real drivers
        return $this->runStatement($sql, function () use ($sql) {
            $this->queries++;
            $error = null;
            if (str_contains($sql, 'LOCKTIMEOUT')) {
                $error = ['Lock wait timeout exceeded; try restarting transaction', 1205, 'HY000'];
            } elseif (str_contains($sql, 'DEADLOCK')) {
                $this->pending = [];
                $this->inTx = false;               // server-side rollback
                $error = ['Deadlock found when trying to get lock; try restarting transaction', 1213, '40001'];
            } elseif (str_contains($sql, 'FAIL')) {
                $error = ["Duplicate entry 'FAIL-value' for key 'items.code'", 1062, '23000'];
            }
            if ($error !== null) {
                [$this->lastError, $errno, $this->lastState] = $error;
                $this->lastErrno = (string)$errno;
                if ($this->returnFalse) {
                    return false;
                }
                throw new mysqli_sql_exception($this->lastError, $errno);
            }
            $this->lastError = $this->lastErrno = $this->lastState = '';
            if ($this->inTx) {
                $this->pending[] = $sql;
            } else {
                $this->committed[] = $sql;
            }
            return true;
        });
    }
    private function txClassifyFailure(string $driverCode, string $sqlState): TX_FAILURE
    {
        return match ($driverCode) {
            '1213' => TX_FAILURE::TRANSACTION_ENDED,
            '1205' => TX_FAILURE::UNCERTAIN,
            default => TX_FAILURE::STATEMENT,
        };
    }
    /** Simulates a later driver operation overwriting the driver's error state. */
    public function clobberDriverError(): void { $this->lastError = $this->lastErrno = $this->lastState = ''; }
    private function txRealBegin(): void
    {
        $this->begins++;
        if ($this->inTx) {                     // MySQL: implicit commit
            $this->committed = array_merge($this->committed, $this->pending);
            $this->pending = [];
        }
        $this->inTx = true;
    }
    private function txRealCommit(): bool
    {
        $this->commits++;
        if ($this->commitFails) {              // mysqli_commit() false with report off
            $this->pending = [];
            $this->inTx = false;
            return false;
        }
        $this->committed = array_merge($this->committed, $this->pending);
        $this->pending = [];
        $this->inTx = false;
        return true;
    }
    private function txRealRollback(): void
    {
        $this->rollbacks++;
        $this->pending = [];
        $this->inTx = false;
    }
    private function txDriverErrorCodes(): array { return [$this->lastErrno, $this->lastState]; }
    private function txDriverErrorMessage(): string { return $this->lastError; }
    public function error(): string|array { return $this->lastError; }
    public function fetchassoc(mixed $result = null): array|false|null { return null; }
    public function fetcharray(mixed $result = null): false|array|null { return null; }
    public function fetchobject(mixed $result = null): object|false|null { return null; }
    public function numrows(mixed $result = null): int|string { return 0; }
    public function affectedRows(): int|string { return 1; }
    public function insert_id(): int|string { return 1; }
    public function real_escape_string(string $param): string { return str_replace("'", "\\'", $param); }
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return 'mysql'; }
}

/** Adapter without TransactionAwareInterface: legacy methods only. */
final class PlainFakeDb implements DatabaseInterface
{
    public function query(string $sql): mixed { return true; }
    public function fetchassoc(mixed $result = null): array|false|null { return null; }
    public function fetcharray(mixed $result = null): false|array|null { return null; }
    public function fetchobject(mixed $result = null): object|false|null { return null; }
    public function numrows(mixed $result = null): int|string { return 0; }
    public function affectedRows(): int|string { return 1; }
    public function insert_id(): int|string { return 1; }
    public function real_escape_string(string $param): string { return $param; }
    public function error(): string|array { return ''; }
    public function startTransaction(): void {}
    public function commitTransaction(): void {}
    public function rollbackTransaction(): void {}
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return 'mysql'; }
}

$ref = new ReflectionClass(Utils::class);
function txUtils(ReflectionClass $ref, DatabaseInterface $db): Utils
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
check('second write fails: description from codes', str_contains((string)$e?->getMessage(), '[1062] duplicate entry'), true);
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
check('nested inner exception: next write refused (aborted)', [$e?->getOperation(), str_contains((string)$e?->getMessage(), 'transaction aborted')], ['INSERT', true]);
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

// --- 8b. doomed transaction refuses every further query ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    try {
        $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'FAIL']);
    } catch (DbQueryException) {
    }
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'B1']);
}));
check('doomed: later write refused before reaching the server', [$e instanceof DbQueryException, $db->queries], [true, 2]);
check('doomed: nothing committed', $db->committed, []);

// --- 8c. deadlock: server already rolled back, later writes must not autocommit ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    try {
        $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'DEADLOCK'], ['id' => 1]);
    } catch (DbQueryException) {
        // retry-less "recovery" that used to autocommit
    }
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'after-deadlock']);
    return 'ok';
}));
check('deadlock: transaction() throws', $e instanceof DbQueryException, true);
check('deadlock: no write persisted in autocommit', $db->committed, []);
check('deadlock: description from codes', DbQueryException::describeError('40001', '1213'), 'deadlock found, transaction rolled back by the server');

// --- 8c-bis. deadlock in a LEGACY transaction, then transaction() (Codex P1) ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L0']);
$res = $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'DEADLOCK'], ['id' => 1]);
check('legacy deadlock: legacy behaviour unchanged (success 0, no exception)', $res['success'], 0);
check('legacy deadlock: connection no longer considers the transaction open', $db->txIsOpen(), false);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'M1']);
    throw new RuntimeException('fail after write');
}));
check('legacy deadlock: transaction() opened its own BEGIN', $db->begins, 2);
check('legacy deadlock: its write was rolled back, not autocommitted', in_array("INSERT INTO items (code) VALUES ('M1') ON DUPLICATE KEY UPDATE code='M1'", $db->committed, true), false);
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L1']);
$u->commitTransaction();
check('legacy deadlock: legacy code goes on as before (autocommit)', count($db->committed), 1);

// --- 8c-ter. uncertain failure (1205) in a LEGACY transaction (Codex P1) ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L0']);
$res = $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'LOCKTIMEOUT'], ['id' => 1]);
check('legacy 1205: legacy behaviour unchanged (success 0)', $res['success'], 0);
check('legacy 1205: still considered open (not known to be closed)', $db->txIsOpen(), true);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'M1'])));
check('legacy 1205: transaction() refuses instead of BEGIN or join', [$e instanceof DbQueryException ? $e->getOperation() : null, str_contains((string)$e?->getMessage(), 'may still be open after error 1205')], ['BEGIN', true]);
check('legacy 1205: no BEGIN issued, nothing written by transaction()', [$db->begins, $db->committed, count($db->pending)], [1, [], 1]);
$u->rollbackTransaction();
check('legacy 1205: after an explicit rollback transaction() works again', $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'M2'])['success']), 1);

$db = new TxFakeDb();
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1']);
    try {
        $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'LOCKTIMEOUT'], ['id' => 1]);
    } catch (DbQueryException) {
    }
    return 'ok';
}));
check('managed 1205: doomed, rolled back', [$e instanceof DbQueryException, $db->committed, $db->rollbacks], [true, [], 1]);

// --- 8c-quater. diagnostics captured at failure time (Codex P2) ---
$db = new TxFakeDb();
$db->returnFalse = true;
$u = txUtils($ref, $db);
$u->startTransaction();
$res = $u->upsert(UPSERT_MODE::UPDATE, 'items', ['code' => 'LOCKTIMEOUT'], ['id' => 1]);
check('report off: upsert error is the driver message', $res['error'], 'Lock wait timeout exceeded; try restarting transaction');
$db->clobberDriverError();
check('internal diagnostics survive later driver operations', $db->txLastFailure(), ['code' => '1205', 'state' => 'HY000', 'message' => 'Lock wait timeout exceeded; try restarting transaction']);
check('error() stays the live driver API (9.0.1 semantics)', $db->error(), '');
$u->rollbackTransaction();
check('after rollback no internal failure recorded', $db->txLastFailure(), null);

// --- 8d. transaction() inside a LEGACY transaction joins it ---
$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L0']);
$ret = $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'M1'])['success']);
check('legacy outer: inner transaction() did not BEGIN/COMMIT', [$ret, $db->begins, $db->commits, $db->committed], [1, 1, 0, []]);
$u->commitTransaction();
check('legacy outer: legacy commit commits both', [$db->commits, count($db->committed)], [1, 2]);

$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L0']);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'M1']);
    throw new RuntimeException('inner');
}));
check('legacy outer, inner fails: exception propagates, nothing committed yet', [$e instanceof RuntimeException, $db->committed, $db->commits], [true, [], 0]);
$res = $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L1']);
check('legacy outer, inner failed: later legacy write refused (success 0)', $res['success'], 0);
$e = caught(fn() => $u->commitTransaction());
check('legacy outer, inner failed: legacy commit throws and rolls back', [$e instanceof DbQueryException, $db->committed, $db->rollbacks, $db->txIsOpen()], [true, [], 1, false]);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'fresh']);
$u->commitTransaction();
check('legacy outer: connection usable afterwards', count($db->committed), 1);

$db = new TxFakeDb();
$u = txUtils($ref, $db);
$u->startTransaction();
$u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'L0']);
caught(fn() => $u->transaction(fn() => throw new RuntimeException('inner')));
$u->rollbackTransaction();
check('legacy outer, inner failed: legacy rollback is the real rollback', [$db->rollbacks, $db->committed, $db->txIsOpen()], [1, [], false]);

// --- 8e. commit failure reported as false (mysqli_report off) ---
$db = new TxFakeDb();
$db->commitFails = true;
$u = txUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'items', ['code' => 'A1'])));
check('commit false: transaction() throws COMMIT', $e instanceof DbQueryException ? $e->getOperation() : null, 'COMMIT');
check('commit false: state reset', $db->txIsOpen(), false);

// --- 8f. adapter without TransactionAwareInterface ---
$u = txUtils($ref, new PlainFakeDb());
$e = caught(fn() => $u->transaction(fn() => 1));
check('plain adapter: transaction() refuses with LogicException', $e instanceof LogicException, true);

// --- 8g. table never derived from where literals can be ---
check('describe: FROM inside a literal is ignored', DbQueryException::describe("SELECT 'from SECRET_LITERAL_VALUE'::integer"), ['SELECT', '']);
check('describe: INSERT table', DbQueryException::describe('INSERT IGNORE INTO `shop`.`items` (a) VALUES (1)'), ['INSERT', 'shop.items']);
check('describe: UPDATE table', DbQueryException::describe("UPDATE items SET a = 'from x'"), ['UPDATE', 'items']);
check('describe: DELETE table', DbQueryException::describe("DELETE FROM items WHERE a = 'x'"), ['DELETE', 'items']);
check('describe: literal first word is not an operation', DbQueryException::describe("SECRET_VALUE FROM x"), ['QUERY', '']);
check('describe: CTE', DbQueryException::describe('WITH x AS (SELECT 1) SELECT * FROM x'), ['SELECT', '']);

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
