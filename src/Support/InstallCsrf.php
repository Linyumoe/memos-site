<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Pre-install CSRF protection: a random double-submit token cookie plus
 * same-origin checks (there is no session secret before installation).
 */
final class InstallCsrf
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function isValidToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1;
    }

    /**
     * @param array<string, mixed> $post
     */
    public static function verify(ServerRequestInterface $request, array $post): bool
    {
        $cookies = $request->getCookieParams();
        $cookieToken = $cookies[Cookies::INSTALL_CSRF] ?? null;
        $submitted = $post['_csrf'] ?? null;
        if ($submitted === null || $submitted === '') {
            $header = $request->getHeaderLine('X-CSRF-Token');
            $submitted = $header !== '' ? $header : null;
        }
        if (!self::isValidToken($cookieToken) || !self::isValidToken($submitted)) {
            return false;
        }
        if (!hash_equals((string) $cookieToken, (string) $submitted)) {
            return false;
        }

        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin !== '') {
            if (!Csrf::sameOrigin($origin, self::originOf($request))) {
                return false;
            }
        }
        $fetchSite = trim($request->getHeaderLine('Sec-Fetch-Site'));
        if ($fetchSite !== '' && strtolower($fetchSite) !== 'same-origin') {
            return false;
        }
        return true;
    }

    public static function originOf(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $scheme = $uri->getScheme() !== '' ? $uri->getScheme() : 'http';
        $host = $uri->getHost();
        $port = $uri->getPort();
        $default = strtolower($scheme) === 'https' ? 443 : 80;
        if ($port !== null && $port !== $default) {
            $host .= ':' . $port;
        }
        return $scheme . '://' . $host;
    }
}
