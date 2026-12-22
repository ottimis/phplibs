<?php

/**
 * Integration test for DB_NATIVE_TYPES on real MySQL/MariaDB and PostgreSQL.
 *
 * Skipped unless the connections are configured (same as TransactionIntegrationTest):
 *   IT_MYSQL=host:port:user:password:db   e.g. 127.0.0.1:33071:root:it:it  (MySQL or MariaDB)
 *   IT_PGSQL=host:port:user:password:db   e.g. 127.0.0.1:54371:postgres:it:it
 *
 * Checks, per driver:
 *  - flag off: fetch types exactly as 9.1.0 (MySQL all strings, PG driver-native);
 *  - flag on: column types from all three fetch methods, also with the result
 *    passed explicitly in nested queries; Utils select()/paging/comboList();
 *  - json(): byte-identical output for numeric columns with the flag off and on,
 *    VARCHAR digits always strings with the flag on;
 *  - timing of a 50k-row select with the flag off and on (printed, not asserted;
 *    set IT_ROWS to change the size).
 *
 * Run: `php tests/NativeTypesIntegrationTest.php`. Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=production');
putenv('NO_NOTIFY=1');
putenv('DB_NATIVE_TYPES');
ini_set('error_log', tempnam(sys_get_temp_dir(), 'ognt'));
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\RouteController;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;
use Slim\Psr7\Factory\ResponseFactory;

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
function flag(bool $on): void
{
    putenv($on ? 'DB_NATIVE_TYPES=true' : 'DB_NATIVE_TYPES');
}
function jsonBody(mixed $data): string
{
    static $controller, $method;
    if (!$controller) {
        $ref = new ReflectionClass(RouteController::class);
        $controller = $ref->newInstanceWithoutConstructor();
        $method = $ref->getMethod('json');
    }
    return (string)$method->invoke($controller, (new ResponseFactory())->createResponse(), $data)->getBody();
}
function rows(Utils $u, string $sql): array
{
    $db = $u->dataBase;
    $r = $db->query($sql);
    $out = [];
    while ($row = $db->fetchassoc($r)) {
        $out[] = $row;
    }
    return $out;
}

$targets = ['mysql' => getenv('IT_MYSQL'), 'pgsql' => getenv('IT_PGSQL')];
$ran = 0;
foreach ($targets as $driver => $conf) {
    if (!$conf) {
        echo "skip {$driver}: IT_" . ($driver === 'mysql' ? 'MYSQL' : 'PGSQL') . " not set\n";
        continue;
    }
    $ran++;
    $pg = $driver === 'pgsql';
    [$host, $port, $user, $pass, $name] = explode(':', $conf);
    $conn = 'nt' . $driver;
    foreach (['DRIVER' => $driver, 'HOST' => $host, 'PORT' => $port, 'USER' => $user, 'PASSWORD' => $pass, 'NAME' => $name] as $k => $v) {
        putenv("DB_{$k}_{$conn}={$v}");
    }

    flag(false);
    $u = Utils::createNew($conn);
    $db = $u->dataBase;
    $r = $db->query($pg ? 'SELECT version() AS v' : 'SELECT VERSION() AS v');
    echo "\n== {$driver}: " . $db->fetchassoc($r)['v'] . " / PHP " . PHP_VERSION . " ==\n";

    $db->query('DROP TABLE IF EXISTS nt_items');
    $db->query($pg
        ? 'CREATE TABLE nt_items (id SERIAL PRIMARY KEY, code VARCHAR(20), ti SMALLINT, bi BIGINT, f4 REAL, f8 DOUBLE PRECISION,
            price NUMERIC(10,2), qty NUMERIC(10,0), big NUMERIC(40,0), flag BOOLEAN, created TIMESTAMP, meta JSONB)'
        : 'CREATE TABLE nt_items (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20), ti TINYINT, bi BIGINT, bu BIGINT UNSIGNED,
            y YEAR, f4 FLOAT, f8 DOUBLE, price DECIMAL(10,2), qty DECIMAL(10,0), big DECIMAL(40,0), flag BOOLEAN, created DATETIME, meta JSON)');
    $base = [
        ['code' => '12345', 'ti' => 1, 'bi' => '-9223372036854775808', 'f4' => 1.1, 'f8' => 5, 'price' => '10.00', 'qty' => 123, 'big' => '1234567890123456789012345678901234567890', 'flag' => true, 'created' => '2026-01-02 03:04:05', 'meta' => ['a' => 1]],
        ['code' => '00100', 'ti' => -2, 'bi' => '9223372036854775807', 'f4' => 0.1, 'f8' => 0.25, 'price' => '19.90', 'qty' => -5, 'big' => '0', 'flag' => false, 'created' => '2020-01-01 00:00:00', 'meta' => []],
        ['code' => '20100', 'ti' => 0, 'bi' => '0', 'f4' => -3.5, 'f8' => -1234.5678, 'price' => '-0.01', 'qty' => 0, 'big' => '-1', 'flag' => true, 'created' => '2021-06-30 12:00:00', 'meta' => ['b' => [1, 2]]],
        ['code' => '1.50', 'ti' => null, 'bi' => null, 'f4' => null, 'f8' => null, 'price' => null, 'qty' => null, 'big' => null, 'flag' => null, 'created' => null, 'meta' => null],
    ];
    if ($pg) {
        // upsert() writes bool as 1/0, which a PG boolean column rejects
        foreach ($base as $i => $row) {
            $base[$i]['flag'] = $row['flag'] === null ? null : ($row['flag'] ? 'true' : 'false');
        }
    } else {
        $extra = [['bu' => '18446744073709551615', 'y' => 2024], ['bu' => '9223372036854775807', 'y' => 1999], ['bu' => '0', 'y' => 2000], ['bu' => null, 'y' => null]];
        foreach ($base as $i => $row) {
            $base[$i] += $extra[$i];
        }
    }
    foreach ($base as $row) {
        $res = $u->upsert(UPSERT_MODE::INSERT, 'nt_items', $row, [], true);
        check('insert ' . $row['code'], $res['success'], 1);
    }

    // --- flag off: 9.1.0 types ---
    $off = rows($u, 'SELECT * FROM nt_items ORDER BY id');
    if ($pg) {
        check('off: PG int native', $off[0]['ti'], 1);
        check('off: PG numeric string', $off[0]['price'], '10.00');
        check('off: PG float native', $off[0]['f8'], 5.0);
        check('off: PG bool native', $off[0]['flag'], true);
    } else {
        $allStrings = true;
        foreach ($off as $row) {
            foreach ($row as $v) {
                $allStrings = $allStrings && ($v === null || is_string($v));
            }
        }
        check('off: MySQL all strings (9.1.0)', $allStrings, true);
    }

    // --- flag on: types from the three fetch methods ---
    flag(true);
    $u2 = Utils::createNew($conn);
    $db2 = $u2->dataBase;
    $on = rows($u2, 'SELECT * FROM nt_items ORDER BY id');
    check('on: id int', $on[0]['id'], 1);
    check('on: varchar digits stay string', [$on[0]['code'], $on[1]['code'], $on[2]['code'], $on[3]['code']], ['12345', '00100', '20100', '1.50']);
    check('on: smallint/tinyint', [$on[0]['ti'], $on[1]['ti'], $on[2]['ti'], $on[3]['ti']], [1, -2, 0, null]);
    check('on: bigint limits', [$on[0]['bi'], $on[1]['bi']], [PHP_INT_MIN, PHP_INT_MAX]);
    check('on: float4', [$on[0]['f4'], $on[1]['f4'], $on[2]['f4']], [1.1, 0.1, -3.5]);
    check('on: float8', [$on[0]['f8'], $on[1]['f8'], $on[2]['f8']], [5.0, 0.25, -1234.5678]);
    check('on: decimal(10,2)', [$on[0]['price'], $on[1]['price'], $on[2]['price']], [10.0, 19.9, -0.01]);
    check('on: decimal(10,0)', [$on[0]['qty'], $on[1]['qty'], $on[2]['qty']], [123, -5, 0]);
    check('on: decimal out of int range stays string', $on[0]['big'], '1234567890123456789012345678901234567890');
    check('on: datetime string', $on[0]['created'], '2026-01-02 03:04:05');
    check('on: json string', is_string($on[0]['meta']), true);
    check('on: boolean', [$on[0]['flag'], $on[1]['flag']], $pg ? [true, false] : [1, 0]);
    if (!$pg) {
        check('on: bigint unsigned max stays string', $on[0]['bu'], '18446744073709551615');
        check('on: bigint unsigned in range', $on[1]['bu'], PHP_INT_MAX);
        check('on: year', $on[0]['y'], 2024);
    }

    $r = $db2->query('SELECT id, code, price FROM nt_items ORDER BY id');
    $arr = $db2->fetcharray($r);
    check('on: fetcharray numeric+name keys', [$arr[0], $arr['id'], $arr[1], $arr['code'], $arr[2], $arr['price']], [1, 1, '12345', '12345', 10.0, 10.0]);
    $obj = $db2->fetchobject($r);
    check('on: fetchobject', [$obj->id, $obj->code, $obj->price], [2, '00100', 19.9]);

    // nested queries with explicit results
    $outer = $db2->query('SELECT id, price FROM nt_items WHERE price IS NOT NULL ORDER BY id');
    $seen = [];
    while ($row = $db2->fetchassoc($outer)) {
        $inner = $db2->query('SELECT code, qty, ' . ($pg ? 'CAST(1.5 AS NUMERIC(4,2))' : 'CAST(1.5 AS DECIMAL(4,2))') . ' AS k FROM nt_items WHERE id = ' . $row['id']);
        $in = $db2->fetchassoc($inner);
        $seen[] = [$row['id'], $row['price'], $in['code'], $in['qty'], $in['k']];
    }
    check('on: nested explicit results', $seen, [[1, 10.0, '12345', 123, 1.5], [2, 19.9, '00100', -5, 1.5], [3, -0.01, '20100', 0, 1.5]]);

    // aliases, joins, aggregates, expressions
    $agg = rows($u2, 'SELECT COUNT(*) AS n, SUM(i.qty) AS s, SUM(i.price) AS sp, AVG(i.ti) AS a, MAX(i.code) AS mc, MIN(i.id) + 1 AS e, j.code AS jc
        FROM nt_items i JOIN nt_items j ON j.id = i.id WHERE i.id = 1 GROUP BY j.code')[0];
    check('on: COUNT', $agg['n'], 1);
    check('on: SUM(decimal scale 0)', $agg['s'], 123);
    check('on: SUM(decimal)', $agg['sp'], 10.0);
    check('on: AVG', $agg['a'], 1.0);
    check('on: MAX(varchar) string', $agg['mc'], '12345');
    check('on: expression', $agg['e'], 2);
    check('on: join alias varchar', $agg['jc'], '12345');

    // Utils: paging total/count, comboList, upsert id
    $page = $u2->select(['select' => ['id', 'code', 'price'], 'from' => 'nt_items'], ['p' => 1, 'c' => 2, 'srt' => 'id', 'o' => 'ASC']);
    check('on: paging total/count', [$page['total'], $page['count']], [4, 2]);
    check('on: paging rows', $page['rows'][0], ['id' => 1, 'code' => '12345', 'price' => 10.0]);
    $combo = $u2->comboList(['table' => 'nt_items', 'text' => 'code', 'order' => 'id']);
    check('on: comboList', $combo[0], ['id' => 1, 'text' => '12345']);
    $ins = $u2->upsert(UPSERT_MODE::INSERT, 'nt_items', ['code' => '777'], [], true);
    check('on: upsert id', [$ins['success'], is_int($ins['id']) || ctype_digit((string)$ins['id'])], [1, true]);
    $many = $u2->upsertMany('nt_items', [['code' => '888'], ['code' => '999']], true);
    check('on: upsertMany', $many['success'], 1);
    $db2->query("DELETE FROM nt_items WHERE code IN ('777', '888', '999')");

    // --- json(): identical for numeric columns, broken case fixed ---
    $numericSql = 'SELECT id, ti, bi, ' . ($pg ? '' : 'bu, y, ') . 'f4, f8, price, qty, big, COUNT(*) OVER () AS cnt, qty * 2 AS twice FROM nt_items ORDER BY id';
    $aggSql = 'SELECT COUNT(*) AS n, SUM(qty) AS s, SUM(price) AS sp, SUM(f8) AS sf, MIN(bi) AS mn, MAX(bi) AS mx FROM nt_items';
    foreach (['rows' => $numericSql, 'aggregates' => $aggSql] as $label => $sql) {
        flag(false);
        $jsonOff = jsonBody(rows(Utils::createNew($conn), $sql));
        flag(true);
        $jsonOn = jsonBody(rows(Utils::createNew($conn), $sql));
        check("json identical off/on ({$label})", $jsonOn, $jsonOff);
    }
    echo "     " . $jsonOn . "\n";
    flag(true);
    check('json on: varchar digits strings', jsonBody(rows($u2, 'SELECT code FROM nt_items ORDER BY id')),
        '[{"code":"12345"},{"code":"00100"},{"code":"20100"},{"code":"1.50"}]');
    flag(false);
    check('json off: unchanged 9.1.0 guess', jsonBody(rows($u, 'SELECT code FROM nt_items ORDER BY id')),
        '[{"code":12345},{"code":"00100"},{"code":20100},{"code":1.5}]');

    // --- timing ---
    $n = (int)(getenv('IT_ROWS') ?: 50000);
    $db->query('DROP TABLE IF EXISTS nt_big');
    $db->query($pg
        ? 'CREATE TABLE nt_big (id SERIAL PRIMARY KEY, code VARCHAR(20), qty INT, price NUMERIC(10,2), rate DOUBLE PRECISION, note TEXT, created TIMESTAMP)'
        : 'CREATE TABLE nt_big (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20), qty INT, price DECIMAL(10,2), rate DOUBLE, note TEXT, created DATETIME)');
    $big = [];
    for ($i = 1; $i <= $n; $i++) {
        $big[] = ['code' => sprintf('%05d', $i), 'qty' => $i % 100, 'price' => sprintf('%d.%02d', $i % 1000, $i % 100), 'rate' => $i / 7, 'note' => "note {$i}", 'created' => '2026-01-01 00:00:00'];
    }
    $u->transaction(fn(Utils $t) => $t->upsertMany('nt_big', $big, true));
    foreach ([false, true] as $f) {
        flag($f);
        $t = Utils::createNew($conn);
        $best = INF;
        for ($k = 0; $k < 3; $k++) {
            $s = hrtime(true);
            $res = $t->select(['select' => ['*'], 'from' => 'nt_big']);
            $best = min($best, (hrtime(true) - $s) / 1e6);
        }
        check("timing select {$n} rows returned", count($res['data']), $n);
        printf("     select %d rows, flag %s: %.1f ms (best of 3)\n", $n, $f ? 'on ' : 'off', $best);
    }
    flag(false);
    $db->query('DROP TABLE IF EXISTS nt_big');
    $db->query('DROP TABLE IF EXISTS nt_items');
}

if ($ran === 0) {
    echo "\nNo database configured: nothing run.\n";
    exit(0);
}
echo $failures === 0 ? "\nALL PASS\n" : "\n{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
