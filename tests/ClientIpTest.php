<?php

/**
 * Standalone test for ClientIp: X-Forwarded-For walked right to left, only
 * behind trusted proxies.
 *
 * No PHPUnit dependency: run directly with `php tests/ClientIpTest.php`.
 * Exits 0 on success, 1 on failure.
 */

putenv('LOG_DRIVER=local');
putenv('TRUSTED_PROXIES');
require __DIR__ . '/../vendor/autoload.php';

use ottimis\phplibs\ClientIp;
use Slim\Psr7\Factory\ServerRequestFactory;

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
function req(string $remote, ?string $xff): \Psr\Http\Message\ServerRequestInterface
{
    $r = (new ServerRequestFactory())->createServerRequest('GET', '/', ['REMOTE_ADDR' => $remote]);
    return $xff === null ? $r : $r->withHeader('X-Forwarded-For', $xff);
}

// --- caso obbligatorio: client 203.0.113.9 dietro ALB 10.0.1.10, header falsificato a ogni richiesta ---
check('spoofed XFF #1 → real client', ClientIp::resolve(req('10.0.1.10', '198.51.100.7, 203.0.113.9')), '203.0.113.9');
check('spoofed XFF #2 → same real client', ClientIp::resolve(req('10.0.1.10', '198.51.100.8, 203.0.113.9')), '203.0.113.9');

// --- REMOTE_ADDR ---
check('no header → REMOTE_ADDR', ClientIp::resolve(req('10.0.1.10', null)), '10.0.1.10');
check('untrusted REMOTE_ADDR: header ignored', ClientIp::resolve(req('203.0.113.50', '1.2.3.4')), '203.0.113.50');
check('only trusted hops → REMOTE_ADDR', ClientIp::resolve(req('10.0.1.10', '10.0.0.5, 192.168.1.1')), '10.0.1.10');
check('malformed entry → REMOTE_ADDR', ClientIp::resolve(req('10.0.1.10', 'evil, 203.0.113.9, garbage')), '10.0.1.10');
check('malformed header → REMOTE_ADDR', ClientIp::resolve(req('10.0.1.10', ',,,')), '10.0.1.10');
check('empty header → REMOTE_ADDR', ClientIp::resolve(req('10.0.1.10', '')), '10.0.1.10');
check('no REMOTE_ADDR → empty string', ClientIp::fromServer([]), '');
check('invalid REMOTE_ADDR → empty string', ClientIp::fromServer(['REMOTE_ADDR' => 'unknown']), '');

// --- chains of trusted proxies ---
check('two trusted hops skipped', ClientIp::resolve(req('10.0.1.10', '198.51.100.7, 203.0.113.9, 10.0.2.20')), '203.0.113.9');
check('multiple XFF headers joined', ClientIp::resolve(req('10.0.1.10', null)->withHeader('X-Forwarded-For', ['198.51.100.7', '203.0.113.9'])), '203.0.113.9');
check('port stripped', ClientIp::resolve(req('10.0.1.10', '203.0.113.9:51234')), '203.0.113.9');
check('client-ip headers ignored', ClientIp::resolve(req('10.0.1.10', null)->withHeader('Client-IP', '1.1.1.1')->withHeader('X-Real-IP', '1.1.1.1')), '10.0.1.10');

// --- IPv6 ---
check('IPv6 client behind IPv6 proxy', ClientIp::resolve(req('fd00::10', '2001:db8::1, 2001:db8::9')), '2001:db8::9');
check('IPv6 bracketed with port', ClientIp::resolve(req('::1', '[2001:db8::9]:443')), '2001:db8::9');
check('IPv6 canonical form', ClientIp::resolve(req('::1', '2001:DB8:0:0::9')), '2001:db8::9');
check('IPv4-mapped REMOTE_ADDR treated as IPv4', ClientIp::resolve(req('::ffff:10.0.1.10', '203.0.113.9')), '203.0.113.9');

// --- TRUSTED_PROXIES ---
putenv('TRUSTED_PROXIES=10.0.1.0/24, 2001:db8:ffff::/48');
check('custom: proxy in range', ClientIp::resolve(req('10.0.1.10', '198.51.100.7, 203.0.113.9')), '203.0.113.9');
check('custom: private network no longer trusted', ClientIp::resolve(req('192.168.1.1', '203.0.113.9')), '192.168.1.1');
check('custom: hop outside range is the client', ClientIp::resolve(req('10.0.1.10', '203.0.113.9, 10.0.2.20')), '10.0.2.20');
check('custom: IPv6 range', ClientIp::resolve(req('2001:db8:ffff:1::1', '203.0.113.9')), '203.0.113.9');
check('custom: /24 boundary', [ClientIp::isTrusted('10.0.1.255'), ClientIp::isTrusted('10.0.2.0')], [true, false]);
putenv('TRUSTED_PROXIES=203.0.113.1, not-an-ip/99, 172.16.0.0/12');
check('custom: single IP + invalid entry ignored', [ClientIp::isTrusted('203.0.113.1'), ClientIp::isTrusted('203.0.113.2'), ClientIp::isTrusted('172.31.255.255')], [true, false, true]);
// IPv4-mapped proxy (Codex P1): address and prefix converted together
putenv('TRUSTED_PROXIES=::ffff:10.0.1.10');
check('mapped single IP: only that proxy trusted', [ClientIp::isTrusted('10.0.1.10'), ClientIp::isTrusted('203.0.113.9'), ClientIp::isTrusted('10.0.1.11')], [true, false, false]);
check('mapped single IP: untrusted peer cannot impose a client', ClientIp::resolve(req('203.0.113.9', '2001:db8::66')), '203.0.113.9');
check('mapped single IP: trusted proxy still works', ClientIp::resolve(req('10.0.1.10', '198.51.100.7, 203.0.113.9')), '203.0.113.9');
putenv('TRUSTED_PROXIES=::ffff:10.0.0.0/104');
check('mapped /104 = 10.0.0.0/8', [ClientIp::isTrusted('10.200.1.1'), ClientIp::isTrusted('11.0.0.1')], [true, false]);
putenv('TRUSTED_PROXIES=::ffff:0:0/95');
check('prefix shorter than mapped space stays IPv6 (IPv4 not trusted)', ClientIp::isTrusted('203.0.113.9'), false);
putenv('TRUSTED_PROXIES=');
check('empty TRUSTED_PROXIES: nothing trusted', ClientIp::resolve(req('10.0.1.10', '203.0.113.9')), '10.0.1.10');
putenv('TRUSTED_PROXIES');

// --- default ranges ---
check('default ranges', array_map([ClientIp::class, 'isTrusted'], ['127.0.0.1', '10.1.2.3', '172.20.0.1', '172.32.0.1', '192.168.0.9', '100.64.3.4', '::1', 'fd12::1', '8.8.8.8', '2001:db8::1']),
    [true, true, true, false, true, true, true, true, false, false]);

echo $failures === 0 ? "\nAll tests passed.\n" : "\n{$failures} test(s) failed.\n";
exit($failures === 0 ? 0 : 1);
