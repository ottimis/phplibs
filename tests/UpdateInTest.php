<?php

/**
 * Standalone test for upsert(UPSERT_MODE::UPDATE) with Utils::in() in the
 * where (→ IN (...)), v9.3.0+. No database: fake connections record the SQL.
 *
 * Real MySQL/PostgreSQL: tests/UpdateInIntegrationTest.php.
 *
 * No PHPUnit dependency: run directly with `php tests/UpdateInTest.php`.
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
use ottimis\phplibs\Logger;
use ottimis\phplibs\schemas\TX_FAILURE;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Traits\TransactionState;
use ottimis\phplibs\Utils;

/**
 * Fake connection with the real TransactionState trait. Records every
 * statement; a statement containing FAIL fails (exception, or false with
 * $returnFalse). affectedRows() = number of values in the last IN (...), or 1.
 */
final class InFakeDb implements DatabaseInterface, TransactionAwareInterface
{
    use TransactionState;

    public array $queries = [];
    public array $committed = [];
    public array $pending = [];
    public bool $inTx = false;
    public int $rollbacks = 0;
    public bool $returnFalse = false;
    private int $affected = 0;
    private string $lastError = '';
    private string $lastErrno = '';
    private string $lastState = '';

    public function __construct(private string $driver = 'mysql') {}

    public function query(string $sql): mixed
    {
        return $this->runStatement($sql, function () use ($sql) {
            $this->queries[] = $sql;
            if (str_contains($sql, 'FAIL')) {
                [$this->lastError, $this->lastErrno, $this->lastState] = ["Duplicate entry 'FAIL' for key 'x'", '1062', '23000'];
                if ($this->returnFalse) {
                    return false;
                }
                throw new mysqli_sql_exception($this->lastError, 1062);
            }
            $this->lastError = $this->lastErrno = $this->lastState = '';
            $this->affected = preg_match('/IN \(([^)]*)\)/', $sql, $m) ? count(explode(', ', $m[1])) : 1;
            if ($this->inTx) {
                $this->pending[] = $sql;
            } else {
                $this->committed[] = $sql;
            }
            return true;
        });
    }
    private function txClassifyFailure(string $driverCode, string $sqlState): TX_FAILURE { return TX_FAILURE::STATEMENT; }
    private function txRealBegin(): void { $this->inTx = true; }
    private function txRealCommit(): bool
    {
        $this->committed = array_merge($this->committed, $this->pending);
        $this->pending = [];
        $this->inTx = false;
        return true;
    }
    private function txRealRollback(): void { $this->rollbacks++; $this->pending = []; $this->inTx = false; }
    private function txDriverErrorCodes(): array { return [$this->lastErrno, $this->lastState]; }
    private function txDriverErrorMessage(): string { return $this->lastError; }
    public function error(): string|array { return $this->lastError; }
    public function fetchassoc(mixed $result = null): array|false|null { return null; }
    public function fetcharray(mixed $result = null): false|array|null { return null; }
    public function fetchobject(mixed $result = null): object|false|null { return null; }
    public function numrows(mixed $result = null): int|string { return 0; }
    public function affectedRows(): int|string { return $this->affected; }
    public function insert_id(): int|string { return 0; }
    public function real_escape_string(string $param): string { return addslashes($param); }
    public function close(): bool { return true; }
    public function freeresult(mixed $result = null): void {}
    public function getDriver(): string { return $this->driver; }
}

$ref = new ReflectionClass(Utils::class);
function inUtils(ReflectionClass $ref, InFakeDb $db): Utils
{
    $utils = $ref->newInstanceWithoutConstructor();
    $ref->getProperty('dataBase')->setValue($utils, $db);
    $ref->getProperty('driver')->setValue($utils, $db->getDriver());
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

foreach (['mysql', 'pgsql'] as $driver) {
    // --- scalari: SQL invariata ---
    $db = new InFakeDb($driver);
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['a' => 1, 'b' => null], ['id' => 5, 'k' => "x'y"]);
    check("$driver scalars: same SQL as before", $db->queries, ["UPDATE t SET a='1', b=NULL WHERE id = '5' AND k = 'x\\'y'"]);
    check("$driver scalars: result keys unchanged", array_keys($res), ['sql', 'affectedRows', 'id', 'success']);

    // --- array di interi ---
    $db = new InFakeDb($driver);
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 'purchase_invoice_lines', ['id_price_update' => 42], ['id' => Utils::in([3, 7, 9])]);
    check("$driver ints: IN", $db->queries, ["UPDATE purchase_invoice_lines SET id_price_update='42' WHERE id IN ('3', '7', '9')"]);
    check("$driver ints: result", $res, [
        'sql' => "UPDATE purchase_invoice_lines SET id_price_update='42' WHERE id IN ('3', '7', '9')",
        'affectedRows' => 3, 'id' => 0, 'success' => 1,
    ]);

    // --- stringhe da escapare, duplicati rimossi ---
    $db = new InFakeDb($driver);
    inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['code' => Utils::in(["O'Brien", 'a\\b', "O'Brien"])]);
    check("$driver strings: escaped + deduped", $db->queries, ["UPDATE t SET v='1' WHERE code IN ('O\\'Brien', 'a\\\\b')"]);

    // --- array e scalari insieme, ordine del where preservato ---
    $db = new InFakeDb($driver);
    inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 'item_prices', ['superseded_by' => null], ['origin' => 'invoice', 'id' => Utils::in([1, 2])]);
    check("$driver mixed", $db->queries, ["UPDATE item_prices SET superseded_by=NULL WHERE origin = 'invoice' AND id IN ('1', '2')"]);

    // --- array vuoto: nessuna query ---
    $db = new InFakeDb($driver);
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in([]), 'origin' => 'x']);
    check("$driver empty: no query", $db->queries, []);
    check("$driver empty: success, 0 rows", [$res['success'], $res['affectedRows']], [1, 0]);

    // --- oltre il blocco: 2500 valori = 3 query, affectedRows sommati ---
    $db = new InFakeDb($driver);
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in(range(1, 2500)), 'origin' => 'x']);
    check("$driver chunks: 3 queries", count($db->queries), 3);
    check("$driver chunks: affectedRows summed", $res['affectedRows'], 2500);
    check("$driver chunks: last block", str_ends_with($db->queries[2], "WHERE id IN ('2001', " . implode(', ', array_map(fn($i) => "'$i'", range(2002, 2500))) . ") AND origin = 'x'"), true);

    // --- due array lunghi: combinazioni di blocchi, ogni IN <= 1000 ---
    $db = new InFakeDb($driver);
    inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['a' => Utils::in(range(1, 1500)), 'b' => Utils::in(range(1, 1001))]);
    $max = max(array_map(fn($q) => max(array_map(fn($m) => count(explode(', ', $m)), (preg_match_all('/IN \(([^)]*)\)/', $q, $mm) ? $mm[1] : []))), $db->queries));
    check("$driver two lists: 2x2 queries", count($db->queries), 4);
    check("$driver two lists: IN size <= 1000", $max <= 1000, true);
}

// --- null o valori non scalari nell'array: errore senza query ---
foreach (['null' => [1, null], 'nested array' => [1, [2]], 'object' => [new stdClass()]] as $label => $bad) {
    $db = new InFakeDb();
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in($bad)]);
    check("invalid ($label): success 0, no query", [$res['success'], $db->queries], [0, []]);
    check("invalid ($label): error without values", str_contains($res['error'], "IN accepts only non-null scalar values"), true);
}

// --- array nudo (es. arrivato dall'input): errore senza query, mai IN ---
foreach (['list' => [1, 2], 'empty' => [], 'nested' => [[1]]] as $label => $raw) {
    $db = new InFakeDb();
    $res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['tenant' => 5, 'id' => $raw]);
    check("raw array ($label): success 0, no query", [$res['success'], $res['affectedRows'], $db->queries], [0, 0, []]);
    check("raw array ($label): error names Utils::in()", str_contains($res['error'], "where 'id': array not allowed, use Utils::in()"), true);
}
$db = new InFakeDb();
$u = inUtils($ref, $db);
$e = caught(fn() => $u->transaction(function (Utils $u) {
    $u->upsert(UPSERT_MODE::INSERT, 'log', ['x' => 1]);
    $u->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => [1, 2]]);
}));
check('raw array in tx: DbQueryException + rollback', [$e instanceof DbQueryException, $db->rollbacks, $db->committed], [true, 1, []]);
putenv('DB_STRICT_WRITES=true');
$db = new InFakeDb();
$e = caught(fn() => inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => [1, 2]]));
check('raw array strict: throws, no query', [$e instanceof DbQueryException, $db->queries], [true, []]);
putenv('DB_STRICT_WRITES');

// --- errore a blocchi fuori da transaction(): failedChunk, blocchi precedenti scritti ---
$db = new InFakeDb();
$ids = range(1, 1500);
$ids[1200] = 'FAIL';
$res = inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in($ids)]);
check('chunk error: result', [$res['success'], $res['failedChunk'], $res['affectedRows'], count($db->committed)], [0, 1, 1000, 1]);
check('chunk error: error/sql as today', [$res['error'], str_contains($res['sql'], 'FAIL')], ["Duplicate entry 'FAIL' for key 'x'", true]);

// --- errore dentro transaction(): DbQueryException e rollback ---
foreach ([false, true] as $returnFalse) {
    $db = new InFakeDb();
    $db->returnFalse = $returnFalse;
    $u = inUtils($ref, $db);
    $e = caught(fn() => $u->transaction(function (Utils $u) use ($ids) {
        $u->upsert(UPSERT_MODE::INSERT, 'log', ['x' => 1]);
        $u->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in($ids)]);
    }));
    $tag = $returnFalse ? ' (false)' : '';
    check("tx$tag: DbQueryException UPDATE", $e instanceof DbQueryException ? [$e->getOperation(), $e->getTable(), $e->getColumns()] : $e, ['UPDATE', 't', ['v']]);
    check("tx$tag: message without values", str_contains($e->getMessage(), 'FAIL'), false);
    check("tx$tag: rollback, nothing committed", [$db->rollbacks, $db->committed], [1, []]);
}

// --- dentro transaction(): array non valido lancia e fa rollback ---
$db = new InFakeDb();
$u = inUtils($ref, $db);
$e = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in([null])])));
check('tx invalid: DbQueryException + rollback', [$e instanceof DbQueryException, $db->rollbacks], [true, 1]);

// --- DB_STRICT_WRITES ---
putenv('DB_STRICT_WRITES=true');
$db = new InFakeDb();
$e = caught(fn() => inUtils($ref, $db)->upsert(UPSERT_MODE::UPDATE, 't', ['v' => 1], ['id' => Utils::in(['FAIL'])]));
check('strict: throws outside tx', $e instanceof DbQueryException, true);
putenv('DB_STRICT_WRITES');

// --- INSERT: il where è ignorato, qualunque cosa contenga ---
$db = new InFakeDb();
inUtils($ref, $db)->upsert(UPSERT_MODE::INSERT, 't', ['v' => 1], ['id' => Utils::in([1])], true);
check('INSERT ignores where', $db->queries, ["INSERT INTO t (v) VALUES ('1')"]);
$db = new InFakeDb();
inUtils($ref, $db)->upsert(UPSERT_MODE::INSERT, 't', ['v' => 1], ['id' => [1]], true);
check('INSERT ignores raw array in where', $db->queries, ["INSERT INTO t (v) VALUES ('1')"]);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
