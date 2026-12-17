<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ServerRequestInterface;

final class Csrf
{
    public static function generate(Config $config): string
    {
        $random = bin2hex(random_bytes(32));
        return $random . '.' . hash_hmac('sha256', $random, $config->sessionSecret());
    }

    public static function isValid(?string $token, Config $config): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$random, $signature] = $parts;
        if (!preg_match('/^[0-9a-f]{64}$/', $random)) {
            return false;
        }
        $expected = hash_hmac('sha256', $random, $config->sessionSecret());
        return hash_equals($expected, $signature);
    }

    public static function submittedToken(ServerRequestInterface $request, array $post): ?string
    {
        $fromPost = $post['_csrf'] ?? null;
        if (is_string($fromPost) && $fromPost !== '') {
            return $fromPost;
        }
        $fromHeader = $request->getHeaderLine('X-CSRF-Token');
        return $fromHeader !== '' ? $fromHeader : null;
    }

    /**
     * Validates the double-submit cookie token, Origin and Sec-Fetch-Site.
     */
    public static function verify(ServerRequestInterface $request, array $post, Config $config): bool
    {
        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin !== '' && !self::sameOrigin($origin, $config->appUrl())) {
            return false;
        }
        $fetchSite = trim($request->getHeaderLine('Sec-Fetch-Site'));
        if ($fetchSite !== '' && strtolower($fetchSite) !== 'same-origin') {
            return false;
        }
        $cookies = $request->getCookieParams();
        $cookieToken = $cookies[Cookies::CSRF] ?? null;
        $submitted = self::submittedToken($request, $post);
        if (!is_string($cookieToken) || !is_string($submitted)) {
            return false;
        }
        if (!self::isValid($cookieToken, $config)) {
            return false;
        }
        return hash_equals($cookieToken, $submitted);
    }

    public static function sameOrigin(string $origin, string $appUrl): bool
    {
        $a = parse_url($origin);
        $b = parse_url($appUrl);
        if (!is_array($a) || !is_array($b) || !isset($a['scheme'], $a['host'], $b['scheme'], $b['host'])) {
            return false;
        }
        $defaultPort = static fn (string $scheme): int => strtolower($scheme) === 'https' ? 443 : 80;
        $portA = $a['port'] ?? $defaultPort($a['scheme']);
        $portB = $b['port'] ?? $defaultPort($b['scheme']);
        return strtolower($a['scheme']) === strtolower($b['scheme'])
            && strtolower($a['host']) === strtolower($b['host'])
            && (int) $portA === (int) $portB;
    }
}
