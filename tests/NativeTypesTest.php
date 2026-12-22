<?php

/**
 * DB_NATIVE_TYPES without a database: cast logic from result metadata
 * (NativeTypes), lazy PostgreSQL column lookup and json() with the flag on/off.
 *
 * No PHPUnit dependency: run directly with `php tests/NativeTypesTest.php`.
 * Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('DB_NATIVE_TYPES');
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\NativeTypes;
use ottimis\phplibs\RouteController;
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

// --- flag ---
check('flag off by default', NativeTypes::enabled(), false);
putenv('DB_NATIVE_TYPES=true');
check('flag on', NativeTypes::enabled(), true);
putenv('DB_NATIVE_TYPES');

// --- castValue ---
$I = NativeTypes::INT;
$D = NativeTypes::DECIMAL;
$F = NativeTypes::FLOAT;
$cases = [
    ['int', $I, '12345', 12345],
    ['int negative', $I, '-2', -2],
    ['int zero', $I, '0', 0],
    ['int BIGINT min', $I, '-9223372036854775808', PHP_INT_MIN],
    ['int BIGINT max', $I, '9223372036854775807', PHP_INT_MAX],
    ['int BIGINT UNSIGNED max stays string', $I, '18446744073709551615', '18446744073709551615'],
    ['int null', $I, null, null],
    ['int already native', $I, 7, 7],
    ['decimal 10.00', $D, '10.00', 10.0],
    ['decimal 19.90', $D, '19.90', 19.9],
    ['decimal scale 0', $D, '123', 123],
    ['decimal negative', $D, '-5', -5],
    ['decimal 0.0', $D, '0.0', 0.0],
    ['decimal out of range integer stays string', $D, '1234567890123456789012345678901234567890', '1234567890123456789012345678901234567890'],
    ['decimal NaN stays string', $D, 'NaN', 'NaN'],
    ['decimal exponent stays string', $D, '1e5', '1e5'],
    ['float 1.1', $F, '1.1', 1.1],
    ['float integral', $F, '5', 5.0],
    ['float garbage stays string', $F, 'abc', 'abc'],
    ['float exponent', $F, '1e20', 1.0E+20],
    ['float negative exponent', $F, '-1.5e-7', -1.5E-7],
    ['float native', $F, 5.0, 5.0],
    ['none keeps digits', NativeTypes::NONE, '00100', '00100'],
];
foreach ($cases as [$label, $kind, $in, $out]) {
    check("castValue {$label}", NativeTypes::castValue($kind, $in), $out);
}

// --- type mapping ---
check('mysqlKind YEAR', NativeTypes::mysqlKind(13), $I);
check('mysqlKind NEWDECIMAL', NativeTypes::mysqlKind(246), $D);
check('mysqlKind DOUBLE', NativeTypes::mysqlKind(5), $F);
check('mysqlKind VARCHAR', NativeTypes::mysqlKind(253), NativeTypes::NONE);
check('mysqlKind JSON', NativeTypes::mysqlKind(245), NativeTypes::NONE);
check('pgsqlKind numeric', NativeTypes::pgsqlKind('numeric'), $D);
check('pgsqlKind int8', NativeTypes::pgsqlKind('int8'), $I);
check('pgsqlKind varchar', NativeTypes::pgsqlKind('varchar'), NativeTypes::NONE);
check('pgsqlKind unknown (meta failed)', NativeTypes::pgsqlKind(null), NativeTypes::NONE);

// --- MySQL map: assoc, both, object, duplicate names ---
$fields = [
    ['name' => 'id', 'type' => 3],
    ['name' => 'code', 'type' => 253],
    ['name' => 'price', 'type' => 246],
    ['name' => 'x', 'type' => 3],
    ['name' => 'x', 'type' => 253],      // duplicate name: last column wins, as in mysqli
];
$t = NativeTypes::forMysql($fields);
check('mysql assoc', $t->castRow(['id' => '1', 'code' => '12345', 'price' => '10.00', 'x' => '7']),
    ['id' => 1, 'code' => '12345', 'price' => 10.0, 'x' => '7']);
check('mysql both', $t->castRow([0 => '1', 'id' => '1', 1 => '00100', 'code' => '00100', 2 => '19.90', 'price' => '19.90', 3 => '7', 4 => '8', 'x' => '8'], true),
    [0 => 1, 'id' => 1, 1 => '00100', 'code' => '00100', 2 => 19.9, 'price' => 19.9, 3 => 7, 4 => '8', 'x' => '8']);
$obj = $t->castRow((object)['id' => '2', 'code' => '20100', 'price' => null, 'x' => '9']);
check('mysql object', get_object_vars($obj), ['id' => 2, 'code' => '20100', 'price' => null, 'x' => '9']);

// --- PostgreSQL lazy map ---
final class FakeStatement
{
    public array $calls = [];

    /** @param list<array{name: string, native_type: string}> $cols */
    public function __construct(private array $cols)
    {
    }

    public function getColumnMeta(int $i): array|false
    {
        $this->calls[] = $i;
        return $this->cols[$i] ?? false;
    }
}
$cols = [
    ['name' => 'id', 'native_type' => 'int4'],
    ['name' => 'code', 'native_type' => 'varchar'],
    ['name' => 'amount', 'native_type' => 'numeric'],
    ['name' => 'note', 'native_type' => 'text'],
    ['name' => 'opt', 'native_type' => 'numeric'],
];
$st = new FakeStatement($cols);
$t = NativeTypes::forPgsql(5);
check('pg row 1', $t->castRow(['id' => 1, 'code' => '12345', 'amount' => '10.00', 'note' => 'hello', 'opt' => null], false, $st),
    ['id' => 1, 'code' => '12345', 'amount' => 10.0, 'note' => 'hello', 'opt' => null]);
check('pg meta only for numeric-looking strings', $st->calls, [1, 2]);
check('pg row 2 (NaN keeps column pending)', $t->castRow(['id' => 2, 'code' => 'AB', 'amount' => '19.90', 'note' => '42', 'opt' => 'NaN'], false, $st),
    ['id' => 2, 'code' => 'AB', 'amount' => 19.9, 'note' => '42', 'opt' => 'NaN']);
check('pg no new meta (classified columns)', $st->calls, [1, 2]);
check('pg row 3', $t->castRow(['id' => 3, 'code' => '00100', 'amount' => '-5', 'note' => 'x', 'opt' => '1.50'], false, $st),
    ['id' => 3, 'code' => '00100', 'amount' => -5, 'note' => 'x', 'opt' => 1.5]);
check('pg meta once per column', $st->calls, [1, 2, 4]);
check('pg row 4 (settled map)', $t->castRow(['id' => 4, 'code' => '20100', 'amount' => '0.00', 'note' => '7', 'opt' => '3'], false, $st),
    ['id' => 4, 'code' => '20100', 'amount' => 0.0, 'note' => '7', 'opt' => 3]);
$o = $t->castRow((object)['id' => 5, 'code' => '1', 'amount' => '2.50', 'note' => '', 'opt' => null], false, $st);
check('pg object', get_object_vars($o), ['id' => 5, 'code' => '1', 'amount' => 2.5, 'note' => '', 'opt' => null]);
check('pg both', $t->castRow([0 => 6, 'id' => 6, 1 => '9', 'code' => '9', 2 => '1.10', 'amount' => '1.10', 3 => 'n', 'note' => 'n', 4 => '8', 'opt' => '8'], true, $st),
    [0 => 6, 'id' => 6, 1 => '9', 'code' => '9', 2 => 1.1, 'amount' => 1.1, 3 => 'n', 'note' => 'n', 4 => 8, 'opt' => 8]);
check('pg no extra meta for both/object', $st->calls, [1, 2, 4]);

// duplicate names: keys resolved from metadata, last column wins
$st = new FakeStatement([['name' => 'v', 'native_type' => 'numeric'], ['name' => 'v', 'native_type' => 'varchar']]);
$t = NativeTypes::forPgsql(2);
check('pg duplicate names', $t->castRow(['v' => '123'], false, $st), ['v' => '123']);
// failed metadata (e.g. aborted transaction): value stays as the driver gave it
$t = NativeTypes::forPgsql(1);
check('pg meta unavailable', $t->castRow(['n' => '1.50'], false, new FakeStatement([])), ['n' => '1.50']);

// --- json() ---
$ref = new ReflectionClass(RouteController::class);
$controller = $ref->newInstanceWithoutConstructor();
$json = $ref->getMethod('json');
$body = static function (mixed $data) use ($json, $controller): string {
    $res = $json->invoke($controller, (new ResponseFactory())->createResponse(), $data);
    return (string)$res->getBody();
};
$codes = ['a' => '12345', 'b' => '00100', 'c' => '20100', 'd' => '1.50'];
check('json flag off: digits guessed as numbers (9.1.0)', $body($codes), '{"a":12345,"b":"00100","c":20100,"d":1.5}');
putenv('DB_NATIVE_TYPES=true');
check('json flag on: strings stay strings', $body($codes), '{"a":"12345","b":"00100","c":"20100","d":"1.50"}');
check('json flag on: native types serialized as they are', $body(['id' => 1, 'p' => 10.0, 'n' => null, 'b' => true]), '{"id":1,"p":10,"n":null,"b":true}');
putenv('DB_NATIVE_TYPES');

echo $failures === 0 ? "\nALL PASS\n" : "\n{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
