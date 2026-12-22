<?php

/**
 * Integration test for upsert(UPSERT_MODE::UPDATE) with Utils::in() in the
 * where (→ IN (...)) on real MySQL/MariaDB and PostgreSQL, v9.3.0+.
 *
 * Skipped unless the connections are configured (same as TransactionIntegrationTest):
 *   IT_MYSQL=host:port:user:password:db   e.g. 127.0.0.1:33071:root:it:it
 *   IT_PGSQL=host:port:user:password:db   e.g. 127.0.0.1:54371:postgres:it:it
 *
 * Run: `php tests/UpdateInIntegrationTest.php`. Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('ENV=production');
putenv('NO_NOTIFY=1');
putenv('DB_STRICT_WRITES');
ini_set('error_log', tempnam(sys_get_temp_dir(), 'ogit'));
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\DbQueryException;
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
function caught(callable $fn): ?Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e;
    }
    return null;
}
/** @return array<string, int> code => v */
function state(Utils $u): array
{
    $out = [];
    foreach ($u->select(['select' => ['code', 'v'], 'from' => 'it_upd', 'order' => 'id'])['data'] as $r) {
        $out[$r['code']] = (int)$r['v'];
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
    [$host, $port, $user, $pass, $name] = explode(':', $conf);
    $conn = 'itin' . $driver;
    putenv("DB_DRIVER_{$conn}={$driver}");
    putenv("DB_HOST_{$conn}={$host}");
    putenv("DB_PORT_{$conn}={$port}");
    putenv("DB_USER_{$conn}={$user}");
    putenv("DB_PASSWORD_{$conn}={$pass}");
    putenv("DB_NAME_{$conn}={$name}");

    echo "\n== {$driver} ==\n";
    $u = Utils::createNew($conn);
    $db = $u->dataBase;
    $db->query('DROP TABLE IF EXISTS it_upd');
    // NOT NULL senza default: è il caso in cui upsertMany() su righe esistenti fallisce in strict mode
    $db->query($driver === 'pgsql'
        ? 'CREATE TABLE it_upd (id SERIAL PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, req VARCHAR(10) NOT NULL, v INT NOT NULL DEFAULT 0)'
        : 'CREATE TABLE it_upd (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, req VARCHAR(10) NOT NULL, v INT NOT NULL DEFAULT 0) ENGINE=InnoDB');
    $codes = ['a', "O'Brien", 'back\\slash', 'd'];
    $u->upsertMany('it_upd', array_map(fn($c) => ['code' => $c, 'req' => 'r'], $codes), true, ['code']);

    // --- IN su id ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 1], ['id' => Utils::in([1, 3])]);
    check("$driver ids: success/affectedRows", [$res['success'], $res['affectedRows']], [1, 2]);
    check("$driver ids: rows", state($u), ['a' => 1, "O'Brien" => 0, 'back\\slash' => 1, 'd' => 0]);

    // --- stringhe da escapare + scalare ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 2], ['code' => Utils::in(["O'Brien", 'back\\slash', 'zzz']), 'req' => 'r']);
    check("$driver strings: affectedRows", $res['affectedRows'], 2);
    check("$driver strings: rows", state($u), ['a' => 1, "O'Brien" => 2, 'back\\slash' => 2, 'd' => 0]);

    // --- array vuoto: nessuna modifica ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 9], ['id' => Utils::in([])]);
    check("$driver empty: success, 0", [$res['success'], $res['affectedRows'], $res['sql']], [1, 0, '']);
    check("$driver empty: untouched", state($u), ['a' => 1, "O'Brien" => 2, 'back\\slash' => 2, 'd' => 0]);

    // --- array nudo: errore, nessuna riga toccata ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 9], ['id' => [1, 2, 3, 4]]);
    check("$driver raw array: success 0, no sql", [$res['success'], $res['sql']], [0, '']);
    check("$driver raw array: untouched", state($u), ['a' => 1, "O'Brien" => 2, 'back\\slash' => 2, 'd' => 0]);

    // --- blocchi: 2500 valori (2 esistenti) ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 3], ['id' => Utils::in(array_merge(range(100, 2597), [2, 4]))]);
    check("$driver chunks: affectedRows summed", [$res['success'], $res['affectedRows']], [1, 2]);
    check("$driver chunks: rows", state($u), ['a' => 1, "O'Brien" => 3, 'back\\slash' => 2, 'd' => 3]);

    // --- errore dentro transaction(): DbQueryException + rollback ---
    $e = caught(fn() => $u->transaction(function (Utils $u) {
        $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['v' => 7], ['id' => Utils::in([1, 2])]);
        $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['req' => null], ['id' => Utils::in([3, 4])]);   // NOT NULL
    }));
    check("$driver tx: DbQueryException UPDATE", $e instanceof DbQueryException ? $e->getOperation() : ($e ? get_class($e) . ': ' . $e->getMessage() : null), 'UPDATE');
    check("$driver tx: rolled back", state($u), ['a' => 1, "O'Brien" => 3, 'back\\slash' => 2, 'd' => 3]);

    // --- errore fuori: success 0 con sql/error come oggi ---
    $res = $u->upsert(UPSERT_MODE::UPDATE, 'it_upd', ['req' => null], ['id' => Utils::in([3, 4])]);
    check("$driver outside tx: success 0 + error", [$res['success'], $res['error'] !== '', str_starts_with($res['sql'], 'UPDATE it_upd')], [0, true, true]);

    $db->query('DROP TABLE it_upd');
}

if ($ran === 0) {
    echo "\nNo database configured: nothing run.\n";
    exit(0);
}
echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
