<?php

namespace ottimis\phplibs;

use Psr\Http\Message\ServerRequestInterface;

/**
 * IP del client dietro proxy, non falsificabile dal client.
 *
 * Parte da REMOTE_ADDR (scritto dal socket, non dal client). Solo se è un
 * proxy fidato percorre X-Forwarded-For da DESTRA a sinistra scartando i
 * proxy fidati: il primo indirizzo non fidato è il client. Il primo elemento
 * di X-Forwarded-For NON è affidabile: un ALB in modalità append (default AWS)
 * aggiunge in coda l'IP che vede e conserva quello che ha mandato il client.
 *
 * Header assente, malformato o composto solo da proxy fidati → REMOTE_ADDR.
 * REMOTE_ADDR assente (CLI) → ''. Client-IP, X-Real-IP e Forwarded sono
 * ignorati: li può scrivere il client.
 *
 * Proxy fidati: TRUSTED_PROXIES (CIDR o IP singoli separati da virgola, IPv4
 * e IPv6); senza la variabile, loopback, reti private e link-local
 * (DEFAULT_TRUSTED). Con un CDN davanti al load balancer (es. Cloudflare) i
 * suoi range vanno aggiunti, altrimenti risulta come client l'IP del CDN.
 */
final class ClientIp
{
    public const array DEFAULT_TRUSTED = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',   // shared address space: usato per i pod in EKS custom networking
        '169.254.0.0/16',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
    ];

    /** Primi 12 byte di un indirizzo IPv4-mapped (::ffff:0:0/96). */
    private const string MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** Massimo numero di voci di X-Forwarded-For esaminate (header gonfiati). */
    private const int MAX_HOPS = 32;

    public static function resolve(ServerRequestInterface $request): string
    {
        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return self::fromServer(
            ['REMOTE_ADDR' => is_string($remote) ? $remote : ''],
            $request->hasHeader('X-Forwarded-For') ? $request->getHeaderLine('X-Forwarded-For') : null
        );
    }

    /**
     * Variante senza PSR-7 (es. $_SERVER). Se $forwardedFor è null si usa
     * $server['HTTP_X_FORWARDED_FOR'].
     */
    public static function fromServer(array $server, ?string $forwardedFor = null): string
    {
        $remote = self::normalize((string)($server['REMOTE_ADDR'] ?? ''));
        if ($remote === null) {
            return '';
        }
        if (!self::isTrusted($remote)) {
            return $remote;
        }

        $header = $forwardedFor ?? ($server['HTTP_X_FORWARDED_FOR'] ?? null);
        if (!is_string($header) || trim($header) === '') {
            return $remote;
        }

        $hops = array_reverse(array_map('trim', explode(',', $header)));
        if (count($hops) > self::MAX_HOPS) {
            $hops = array_slice($hops, 0, self::MAX_HOPS);
        }
        foreach ($hops as $hop) {
            $ip = self::normalize($hop);
            if ($ip === null) {
                // Header malformato: non si sa chi ha scritto cosa
                return $remote;
            }
            if (!self::isTrusted($ip)) {
                return $ip;
            }
        }

        return $remote;
    }

    public static function isTrusted(string $ip): bool
    {
        $ip = self::normalize($ip);
        if ($ip === null) {
            return false;
        }
        $bin = inet_pton($ip);
        foreach (self::trustedRanges() as [$net, $bits]) {
            if (strlen($net) === strlen($bin) && self::inRange($bin, $net, $bits)) {
                return true;
            }
        }
        return false;
    }

    /**
     * IP valido in forma canonica, o null. Accetta "1.2.3.4:port",
     * "[::1]:port", "[::1]"; IPv4-mapped (::ffff:1.2.3.4) → IPv4.
     */
    private static function normalize(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d{1,5})?$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $value, $m)) {
            $value = $m[1];
        }
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = inet_pton($value);
        if (strlen($bin) === 16 && str_starts_with($bin, self::MAPPED_PREFIX)) {
            return inet_ntop(substr($bin, 12));
        }
        return inet_ntop($bin);
    }

    /** @return list<array{0: string, 1: int}> [rete binaria, bit del prefisso] */
    private static function trustedRanges(): array
    {
        static $cache = null;
        $env = getenv('TRUSTED_PROXIES');
        $key = $env === false ? "\0default" : $env;
        if ($cache !== null && $cache[0] === $key) {
            return $cache[1];
        }

        $entries = $env === false ? self::DEFAULT_TRUSTED : explode(',', $env);
        $ranges = [];
        foreach ($entries as $entry) {
            $range = self::parseCidr(trim($entry));
            if ($range !== null) {
                $ranges[] = $range;
            } elseif (trim($entry) !== '') {
                error_log('ClientIp: voce TRUSTED_PROXIES non valida ignorata: ' . trim($entry));
            }
        }
        $cache = [$key, $ranges];

        return $ranges;
    }

    /**
     * Rete e prefisso, letti nella famiglia in cui sono scritti. Gli indirizzi
     * confrontati arrivano normalizzati (IPv4-mapped → IPv4), quindi una rete
     * IPv4-mapped (::ffff:a.b.c.d/n con n >= 96) viene convertita in IPv4
     * spostando insieme indirizzo E prefisso: ::ffff:10.0.1.10 → 10.0.1.10/32.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function parseCidr(string $cidr): ?array
    {
        if ($cidr === '') {
            return null;
        }
        [$ip, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $ip = trim((string)$ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = inet_pton($ip);
        $max = strlen($bin) * 8;
        if ($bits === null) {
            $bits = $max;
        } elseif (!ctype_digit($bits) || (int)$bits > $max) {
            return null;
        }
        $bits = (int)$bits;

        if ($max === 128 && $bits >= 96 && str_starts_with($bin, self::MAPPED_PREFIX)) {
            return [substr($bin, 12), $bits - 96];
        }

        return [$bin, $bits];
    }

    private static function inRange(string $ip, string $net, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if ($bytes > 0 && substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ip[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
