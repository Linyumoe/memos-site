<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ServerRequestInterface;

final class ClientIp
{
    /**
     * Default: REMOTE_ADDR only. Forwarded headers are honoured only when
     * TRUSTED_PROXY is configured AND the request comes from a trusted proxy.
     */
    public static function resolve(ServerRequestInterface $request, string $trustedProxy): string
    {
        $remote = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');
        $trusted = self::parseTrustedList($trustedProxy);
        if ($trusted === [] || !self::isTrusted($remote, $trusted)) {
            return $remote;
        }

        $forwarded = trim($request->getHeaderLine('Forwarded'));
        if ($forwarded !== '') {
            $ips = self::parseForwarded($forwarded);
            $resolved = self::rightmostUntrusted($ips, $trusted);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        $xff = trim($request->getHeaderLine('X-Forwarded-For'));
        if ($xff !== '') {
            $ips = array_map('trim', explode(',', $xff));
            $resolved = self::rightmostUntrusted($ips, $trusted);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return $remote;
    }

    /**
     * @return list<string>
     */
    private static function parseTrustedList(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }
        $items = [];
        foreach (explode(',', $value) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * @param list<string> $trusted
     */
    private static function isTrusted(string $ip, array $trusted): bool
    {
        foreach ($trusted as $entry) {
            if (self::ipInCidr($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bitsRaw] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        if (!preg_match('/^\d{1,3}$/', $bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        $remaining = $bits % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        if ($remaining > 0) {
            $mask = (0xFF << (8 - $remaining)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<string>
     */
    private static function parseForwarded(string $header): array
    {
        $ips = [];
        foreach (explode(',', $header) as $element) {
            foreach (explode(';', $element) as $param) {
                $param = trim($param);
                if (stripos($param, 'for=') !== 0) {
                    continue;
                }
                $ips[] = trim(substr($param, 4), " \t\"");
            }
        }
        return $ips;
    }

    /**
     * @param list<string> $ips
     * @param list<string> $trusted
     */
    private static function rightmostUntrusted(array $ips, array $trusted): ?string
    {
        for ($i = count($ips) - 1; $i >= 0; $i--) {
            $candidate = self::normalizeIpToken($ips[$i]);
            if ($candidate === null) {
                continue;
            }
            if (self::isTrusted($candidate, $trusted)) {
                continue;
            }
            return $candidate;
        }
        return null;
    }

    private static function normalizeIpToken(string $token): ?string
    {
        $token = trim($token, " \t\"");
        if ($token === '' || strcasecmp($token, 'unknown') === 0) {
            return null;
        }
        if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::\d+)?$/', $token, $m)) {
            return filter_var($m[1], FILTER_VALIDATE_IP) ? $m[1] : null;
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $token, $m)) {
            return filter_var($m[1], FILTER_VALIDATE_IP) ? $m[1] : null;
        }
        if (preg_match('/^[0-9A-Fa-f:.]+$/', $token) && filter_var($token, FILTER_VALIDATE_IP)) {
            return $token;
        }
        return null;
    }
}
