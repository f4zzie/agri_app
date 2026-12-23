<?php

declare(strict_types=1);

namespace App;

/**
 * Works out the client's address when PHP sits behind a reverse proxy.
 *
 * X-Forwarded-For and X-Forwarded-Proto are only believed when the request
 * itself came from a trusted proxy (TRUSTED_PROXIES, comma-separated CIDRs).
 * The header is read from the right: each trusted hop is skipped and the first
 * address that is not a trusted proxy is the client. Entries to its left were
 * supplied by the client and are never used.
 */
final class ClientIp
{
    /** @param array<string, mixed> $server usually $_SERVER */
    public static function resolve(array $server, string $trustedProxies): string
    {
        $remote = self::validIp($server['REMOTE_ADDR'] ?? null) ?? '0.0.0.0';
        $trusted = self::parseCidrs($trustedProxies);
        if (!self::inAny($remote, $trusted)) {
            return $remote;
        }

        $hops = array_reverse(array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach ($hops as $hop) {
            $ip = self::validIp($hop);
            if ($ip === null) {
                return $remote; // malformed chain: do not guess
            }
            if (!self::inAny($ip, $trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** @param array<string, mixed> $server */
    public static function isHttps(array $server, string $trustedProxies): bool
    {
        if (($server['HTTPS'] ?? '') === 'on') {
            return true;
        }
        $remote = self::validIp($server['REMOTE_ADDR'] ?? null);
        return $remote !== null
            && self::inAny($remote, self::parseCidrs($trustedProxies))
            && strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    private static function validIp(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $ip = filter_var($value, FILTER_VALIDATE_IP);
        return $ip === false ? null : $ip;
    }

    /** @return list<array{0:string,1:int}> packed network address and prefix length */
    private static function parseCidrs(string $list): array
    {
        $out = [];
        foreach (explode(',', $list) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            [$addr, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $packed = self::validIp($addr) !== null ? inet_pton($addr) : false;
            if ($packed === false) {
                continue;
            }
            $max = strlen($packed) * 8;
            $prefix = $bits === null ? $max : (ctype_digit($bits) ? (int) $bits : -1);
            if ($prefix < 0 || $prefix > $max) {
                continue;
            }
            $out[] = [$packed, $prefix];
        }
        return $out;
    }

    /** @param list<array{0:string,1:int}> $cidrs */
    private static function inAny(string $ip, array $cidrs): bool
    {
        $packed = inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($cidrs as [$net, $prefix]) {
            if (strlen($net) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv($prefix, 8);
            $rem = $prefix % 8;
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            if ($rem === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
