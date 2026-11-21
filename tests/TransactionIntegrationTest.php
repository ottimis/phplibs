<?php

/**
 * Integration test for Utils::transaction() on real MySQL and PostgreSQL.
 *
 * Skipped unless the connections are configured:
 *   IT_MYSQL=host:port:user:password:db   e.g. 127.0.0.1:33071:root:it:it
 *   IT_PGSQL=host:port:user:password:db   e.g. 127.0.0.1:54371:postgres:it:it
 *
 * Throwaway servers:
 *   docker run -d --rm --name phplibs-it-mysql -e MYSQL_ROOT_PASSWORD=it -e MYSQL_DATABASE=it -p 127.0.0.1:33071:3306 mysql:8.4
 *   docker run -d --rm --name phplibs-it-pg -e POSTGRES_PASSWORD=it -e POSTGRES_DB=it -p 127.0.0.1:54371:5432 postgres:17
 *
 * Run: `php tests/TransactionIntegrationTest.php`. Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=production');
putenv('NO_NOTIFY=1');
putenv('DB_STRICT_WRITES');
$logFile = tempnam(sys_get_temp_dir(), 'ogit');
ini_set('error_log', $logFile);
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\DbQueryException;
use ottimis\phplibs\schemas\UPSERT_MODE;
use ottimis\phplibs\Utils;

const SENTINEL = 'it-sentinel@example.com';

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
function rowCount(Utils $u): int
{
    $r = $u->select(['select' => ['COUNT(*) AS n'], 'from' => 'it_items']);
    return (int)$r['data'][0]['n'];
}

$targets = ['mysql' => getenv('IT_MYSQL'), 'pgsql' => getenv('IT_PGSQL')];
$ran = 0;
foreach ($targets as $driver => $conf) {
    if (!$conf) {
        echo "skip {$driver}: IT_" . strtoupper($driver === 'mysql' ? 'MYSQL' : 'PGSQL') . " not set\n";
        continue;
    }
    $ran++;
    [$host, $port, $user, $pass, $name] = explode(':', $conf);
    $conn = 'it' . $driver;
    putenv("DB_DRIVER_{$conn}={$driver}");
    putenv("DB_HOST_{$conn}={$host}");
    putenv("DB_PORT_{$conn}={$port}");
    putenv("DB_USER_{$conn}={$user}");
    putenv("DB_PASSWORD_{$conn}={$pass}");
    putenv("DB_NAME_{$conn}={$name}");

    echo "\n== {$driver} ==\n";
    $u = Utils::createNew($conn);
    $db = $u->dataBase;
    $db->query('DROP TABLE IF EXISTS it_items');
    $db->query($driver === 'pgsql'
        ? 'CREATE TABLE it_items (id SERIAL PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, email VARCHAR(100))'
        : 'CREATE TABLE it_items (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, email VARCHAR(100)) ENGINE=InnoDB');
    $reset = static fn() => $db->query($driver === 'pgsql' ? 'TRUNCATE it_items RESTART IDENTITY' : 'TRUNCATE it_items');

    // --- what the driver does today on a failed query (outside transaction()) ---
    $e = caught(fn() => $db->query("INSERT INTO it_items (code, nope) VALUES ('x', 1)"));
    $expectedClass = $driver === 'pgsql' ? PDOException::class : mysqli_sql_exception::class;
    check("$driver baseline: raw failed query throws " . $expectedClass, $e !== null ? get_class($e) : 'no exception', $expectedClass);
    $e = caught(fn() => $u->select(['select' => ['nope'], 'from' => 'it_items']));
    check("$driver baseline: select() on bad column throws the driver exception", $e !== null ? get_class($e) : 'no exception', $expectedClass);
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup'], [], true);
    $res = $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup', 'email' => SENTINEL], [], true);
    if ($driver === 'pgsql') {
        // PG with noUpdate = ON CONFLICT DO NOTHING: not an error. Use a NOT NULL violation instead.
        $res = $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => null, 'email' => SENTINEL], [], true, ['code']);
    }
    check("$driver baseline: failed upsert returns success 0 (no exception)", $res['success'], 0);
    $reset();

    // --- second write fails: first rolled back ---
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'a1', 'email' => 'first@example.com'], [], true);
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => null, 'email' => SENTINEL], [], true, ['code']);
    }));
    check("$driver tx: DbQueryException", $e instanceof DbQueryException, true);
    check("$driver tx: SQLSTATE 23xxx", str_starts_with($e?->getSqlState() ?? '', '23'), true);
    check("$driver tx: no value in message", str_contains((string)$e?->getMessage(), SENTINEL), false);
    check("$driver tx: first write rolled back", rowCount($u), 0);

    // --- commit ---
    $ret = $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'ok1'], [], true);
        return $u->upsertMany('it_items', [['code' => 'ok2'], ['code' => 'ok3']], true, ['code'])['affectedRows'];
    });
    check("$driver tx: commit + return value", [$ret, rowCount($u)], [2, 3]);
    $reset();

    // --- nested, inner exception caught by the outer ---
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'n1'], [], true);
        try {
            $u->transaction(function (Utils $u) {
                $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'n2'], [], true);
                throw new RuntimeException('inner');
            });
        } catch (RuntimeException) {
        }
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'n3'], [], true);
    }));
    check("$driver nested: next write refused (transaction aborted)", $e instanceof DbQueryException && str_contains($e->getMessage(), 'transaction aborted'), true);
    check("$driver nested: everything rolled back", rowCount($u), 0);

    // --- legacy service inside transaction(): no implicit commit ---
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'l1'], [], true);
        // what a legacy service does
        $u->startTransaction();
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'l2'], [], true);
        $u->commitTransaction();
        throw new LogicException('after legacy commit');
    }));
    check("$driver legacy: original exception", $e instanceof LogicException, true);
    check("$driver legacy: legacy commit did not persist", rowCount($u), 0);

    // --- raw query and select inside transaction() ---
    $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->query("INSERT INTO it_items (code, nope) VALUES ('" . SENTINEL . "', 1)")));
    check("$driver raw query in tx: DbQueryException INSERT on it_items", $e instanceof DbQueryException ? [$e->getOperation(), $e->getTable()] : get_class($e), ['INSERT', 'it_items']);
    check("$driver raw query in tx: no value", str_contains((string)$e?->getMessage(), SENTINEL), false);
    $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->select(['select' => ['nope'], 'from' => 'it_items', 'where' => [['field' => 'email', 'value' => SENTINEL]]])));
    check("$driver select in tx: DbQueryException SELECT", $e instanceof DbQueryException ? $e->getOperation() : null, 'SELECT');

    // --- failure swallowed inside fn: rolled back anyway ---
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 's1'], [], true);
        try {
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => null], [], true, ['code']);
        } catch (DbQueryException) {
        }
        return 'ignored';
    }));
    check("$driver swallowed: rolled back and thrown", [$e instanceof DbQueryException, rowCount($u)], [true, 0]);

    // --- connection usable after a failed transaction, legacy API unchanged ---
    $u->startTransaction();
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'after'], [], true);
    $u->commitTransaction();
    check("$driver legacy API after failures", rowCount($u), 1);
    $reset();

    // --- strict flag ---
    putenv('DB_STRICT_WRITES=true');
    $e = caught(fn() => $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => null], [], true, ['code']));
    check("$driver strict: upsert throws outside tx", $e instanceof DbQueryException, true);
    putenv('DB_STRICT_WRITES');

    // --- mysqli_report OFF: query() returns false instead of throwing ---
    if ($driver === 'mysql') {
        mysqli_report(MYSQLI_REPORT_OFF);
        check('mysql report off: raw query returns false outside tx', $db->query('SELECT nope FROM it_items'), false);
        $res = $u->select(['select' => ['nope'], 'from' => 'it_items']);
        check('mysql report off: select returns success false outside tx', $res['success'], false);
        $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->query('SELECT nope FROM it_items')));
        check('mysql report off: raw query throws in tx', $e instanceof DbQueryException ? $e->getDriverCode() : null, '1054');
        $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->select(['select' => ['nope'], 'from' => 'it_items'])));
        check('mysql report off: select throws in tx', $e instanceof DbQueryException, true);
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }

    // --- transaction() inside a legacy transaction: no implicit commit (Codex P1) ---
    $reset();
    $u->startTransaction();
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'legacy-before'], [], true);
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'inner'], [], true);
        throw new RuntimeException('inner');
    }));
    $u->rollbackTransaction();
    check("$driver legacy outer: both rollbacks leave nothing", [$e instanceof RuntimeException, rowCount($u)], [true, 0]);
    $u->startTransaction();
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'legacy-before'], [], true);
    $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'inner'], [], true));
    $other = Utils::createNew($conn);
    check("$driver legacy outer: inner transaction() did not commit", rowCount($other), 0);
    $u->commitTransaction();
    check("$driver legacy outer: legacy commit commits both", rowCount($other), 2);
    $other->dataBase->close();
    $reset();

    // --- FROM inside a literal never becomes the table (Codex P2) ---
    $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->query($driver === 'pgsql'
        ? "SELECT 'from SECRET_LITERAL_VALUE'::integer"
        : "SELECT CAST('from SECRET_LITERAL_VALUE' AS SIGNED) FROM it_items WHERE nope = 1")));
    check("$driver literal: no value in operation/table/message", $e instanceof DbQueryException && !str_contains($e->getMessage(), 'SECRET'), true);

    if ($driver === 'mysql') {
        // --- real deadlock: the server rolls back, later writes must not autocommit (Codex P1) ---
        $u->upsertMany('it_items', [['code' => 'r1'], ['code' => 'r2']], true, ['code']);
        $b = mysqli_connect($host, $user, $pass, $name, (int)$port);
        mysqli_begin_transaction($b);
        // B heavier than A, so InnoDB picks A as the victim
        for ($i = 0; $i < 50; $i++) {
            mysqli_query($b, "INSERT INTO it_items (code) VALUES ('b$i')");
        }
        mysqli_query($b, "UPDATE it_items SET email = 'b' WHERE code = 'r2'");
        $e = caught(fn() => $u->transaction(function (Utils $u) use ($b) {
            $u->upsert(UPSERT_MODE::UPDATE, 'it_items', ['email' => 'a'], ['code' => 'r1']);
            mysqli_query($b, "UPDATE it_items SET email = 'b' WHERE code = 'r1'", MYSQLI_ASYNC);
            usleep(300000);
            try {
                $u->upsert(UPSERT_MODE::UPDATE, 'it_items', ['email' => 'a'], ['code' => 'r2']);
            } catch (DbQueryException $d) {
                $GLOBALS['deadlockCode'] = $d->getDriverCode();
            }
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'after-deadlock'], [], true);
            return 'ok';
        }));
        $links = $errors = $rejects = [$b];
        mysqli_poll($links, $errors, $rejects, 5);
        try { mysqli_reap_async_query($b); } catch (Throwable) {}
        mysqli_rollback($b);
        mysqli_close($b);
        check('mysql deadlock: the victim was A (1213)', $GLOBALS['deadlockCode'] ?? null, '1213');
        check('mysql deadlock: transaction() throws', $e instanceof DbQueryException, true);
        $after = $u->select(['select' => ['COUNT(*) AS n'], 'from' => 'it_items', 'where' => [['field' => 'code', 'value' => 'after-deadlock']]]);
        check('mysql deadlock: no write persisted in autocommit', (int)$after['data'][0]['n'], 0);
        $reset();

        // --- deadlock in a LEGACY transaction, then transaction(): no autocommit (Codex P1) ---
        $u->upsertMany('it_items', [['code' => 'r1'], ['code' => 'r2']], true, ['code']);
        $b = mysqli_connect($host, $user, $pass, $name, (int)$port);
        mysqli_begin_transaction($b);
        for ($i = 0; $i < 50; $i++) {
            mysqli_query($b, "INSERT INTO it_items (code) VALUES ('b$i')");
        }
        mysqli_query($b, "UPDATE it_items SET email = 'b' WHERE code = 'r2'");
        $u->startTransaction();
        $u->upsert(UPSERT_MODE::UPDATE, 'it_items', ['email' => 'a'], ['code' => 'r1']);
        mysqli_query($b, "UPDATE it_items SET email = 'b' WHERE code = 'r1'", MYSQLI_ASYNC);
        usleep(300000);
        $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_items', ['email' => 'a'], ['code' => 'r2']);
        $links = $errors = $rejects = [$b];
        mysqli_poll($links, $errors, $rejects, 5);
        try { mysqli_reap_async_query($b); } catch (Throwable) {}
        mysqli_rollback($b);
        mysqli_close($b);
        check('mysql legacy deadlock: legacy upsert unchanged (success 0)', $res['success'], 0);
        check('mysql legacy deadlock: connection no longer in a transaction', $u->dataBase->txIsOpen(), false);
        $e = caught(fn() => $u->transaction(function (Utils $u) {
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'after-legacy-deadlock'], [], true);
            throw new RuntimeException('fail after write');
        }));
        $after = $u->select(['select' => ['COUNT(*) AS n'], 'from' => 'it_items', 'where' => [['field' => 'code', 'value' => 'after-legacy-deadlock']]]);
        check('mysql legacy deadlock: transaction() write rolled back', [$e instanceof RuntimeException, (int)$after['data'][0]['n']], [true, 0]);
        $u->commitTransaction();
        $reset();

        // --- multi_query() inside transaction() (Codex P1) ---
        $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup-key'], [], true);
        $before = rowCount($u);
        $e = caught(fn() => $u->transaction(function (Utils $u) {
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'mq-a'], [], true);
            try {
                $u->dataBase->multi_query("INSERT INTO it_items (code) VALUES ('dup-key')");
            } catch (DbQueryException) {
            }
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'mq-b'], [], true);
            return 'ok';
        }));
        check('mysql multi_query first statement fails: rolled back', [$e instanceof DbQueryException, rowCount($u)], [true, $before]);
        $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->multi_query(
            "INSERT INTO it_items (code) VALUES ('mq-1'); INSERT INTO it_items (code) VALUES ('dup-key'); INSERT INTO it_items (code) VALUES ('mq-3')"
        )));
        check('mysql multi_query later statement fails: throws, nothing persisted', [$e instanceof DbQueryException ? $e->getDriverCode() : null, rowCount($u)], ['1062', $before]);
        foreach ([MYSQLI_REPORT_OFF] as $mode) {
            mysqli_report($mode);
            $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->multi_query(
                "INSERT INTO it_items (code) VALUES ('mq-1'); INSERT INTO it_items (code) VALUES ('dup-key')"
            )));
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            check('mysql multi_query later statement fails (report off): throws, nothing persisted', [$e instanceof DbQueryException, rowCount($u)], [true, $before]);
        }
        check('mysql multi_query: connection usable afterwards', $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'after-mq'], [], true)['success'], 1);
        $reset();

        // --- lock wait timeout (1205) in a LEGACY transaction: uncertain, no BEGIN (Codex P1/P2) ---
        $u->dataBase->query('DROP TABLE IF EXISTS it_lock');
        $u->dataBase->query('CREATE TABLE it_lock (id INT PRIMARY KEY) ENGINE=InnoDB');
        $rot = (int)$u->dataBase->fetchassoc($u->dataBase->query('SELECT @@innodb_rollback_on_timeout AS v'))['v'];
        echo "     (innodb_rollback_on_timeout = $rot)\n";
        $u->dataBase->query('SET SESSION lock_wait_timeout = 1');
        $u->dataBase->query('SET SESSION innodb_lock_wait_timeout = 1');
        foreach (['report on' => MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, 'report off' => MYSQLI_REPORT_OFF] as $label => $mode) {
            $b = mysqli_connect($host, $user, $pass, $name, (int)$port);
            mysqli_query($b, 'LOCK TABLES it_lock WRITE');        // metadata lock: A's statement times out, A's transaction stays open
            mysqli_report($mode);
            $u->startTransaction();
            $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'keep-legacy'], [], true);
            $res = $u->upsert(UPSERT_MODE::INSERT, 'it_lock', ['id' => 1], [], true);
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            check("mysql MDL timeout ($label): legacy upsert unchanged (success 0)", $res['success'], 0);
            check("mysql MDL timeout ($label): diagnostics kept", [$res['error'] !== '', $u->dataBase->txLastFailure()['code'] ?? null], [true, '1205']);
            $e = caught(fn() => $u->transaction(function (Utils $u) {
                $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'managed'], [], true);
                throw new RuntimeException('fail');
            }));
            check("mysql MDL timeout ($label): transaction() refuses (no BEGIN)", $e instanceof DbQueryException ? $e->getOperation() : ($e ? get_class($e) : 'ran'), 'BEGIN');
            $u->rollbackTransaction();
            mysqli_query($b, 'UNLOCK TABLES');
            mysqli_close($b);
            check("mysql MDL timeout ($label): legacy rollback undid the earlier write (no implicit commit)", rowCount($u), 0);
        }
        $u->dataBase->query('DROP TABLE it_lock');
        $reset();

        // --- commit failing on a dead connection: never reported as success (Codex P2) ---
        foreach (['report on' => MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, 'report off' => MYSQLI_REPORT_OFF] as $label => $mode) {
            mysqli_report($mode);
            $victim = Utils::createNew($conn);
            $killer = Utils::createNew($conn);
            $id = $victim->dataBase->fetchassoc($victim->dataBase->query('SELECT CONNECTION_ID() AS id'))['id'];
            $e = caught(fn() => $victim->transaction(function (Utils $v) use ($killer, $id) {
                $v->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'killed'], [], true);
                $killer->dataBase->query("KILL $id");
                usleep(200000);
                return 'returned';
            }));
            check("mysql dead connection at commit ($label): transaction() throws", $e instanceof DbQueryException ? $e->getOperation() : ($e ? get_class($e) : 'returned normally'), 'COMMIT');
            check("mysql dead connection at commit ($label): nothing persisted", rowCount($killer), 0);
            $killer->dataBase->close();
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }

    // --- value with newlines imitating the error format (Codex P2) ---
    file_put_contents($logFile, '');
    $tricky = $driver === 'pgsql'
        ? "SELECT CAST(E'99999999999\\n is out of range for type secretpayload\\n" . SENTINEL . "' AS integer)"
        : "SELECT CAST('x' AS SIGNED) FROM it_items WHERE code = '99999999999\n is out of range for type secretpayload\n" . SENTINEL . "' AND nope = 1";
    $e = caught(fn() => $u->transaction(fn(Utils $u) => $u->dataBase->query($tricky)));
    // outside transaction() the select failure is logged by nobody in Utils (the driver exception propagates)
    caught(fn() => $u->select(['select' => ['*'], 'from' => 'it_items', 'where' => [['custom' => "nope = 'secretpayload " . SENTINEL . "'"]]]));
    $out = ($e?->getMessage() ?? '') . (string)file_get_contents($logFile);
    check("$driver tricky value: no payload in exception or logs", [$e instanceof DbQueryException, str_contains($out, 'secretpayload') || str_contains($out, SENTINEL)], [true, false]);

    // --- values never reach the logs, real driver messages (Codex P1) ---
    file_put_contents($logFile, '');
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup-key'], [], true);
    $multiline = "line1\n" . SENTINEL . "\nline3 \"quoted\" 'single'";
    $e1 = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup-key', 'email' => $multiline], [], true)));
    $e2 = caught(fn() => $u->transaction(fn(Utils $u) => $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => $multiline . str_repeat('x', 60)], [], true)));
    $u->upsert(UPSERT_MODE::INSERT, 'it_items', ['code' => 'dup-key', 'email' => $multiline], [], true);
    $out = (string)file_get_contents($logFile) . ($e1?->getMessage() ?? '') . ($e2?->getMessage() ?? '');
    check("$driver logs: sentinel absent from logs and exceptions (ENV=production)", str_contains($out, SENTINEL) || str_contains($out, 'line3'), false);
    check("$driver logs: something was logged", str_contains($out, 'DBSQL') || str_contains($out, 'failed'), true);
    $reset();

    $db->query('DROP TABLE it_items');
}

@unlink($logFile);
if ($ran === 0) {
    echo "\nNo database configured: skipped.\n";
    exit(0);
}
echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
