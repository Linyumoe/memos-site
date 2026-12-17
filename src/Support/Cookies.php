<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ResponseInterface;

final class Cookies
{
    public const SESSION = 'memos_session';
    public const CSRF = 'csrf_token';
    public const FLASH = 'memo_flash';
    public const TZ = 'tz';
    public const INSTALL_CSRF = 'install_csrf';

    public static function set(
        ResponseInterface $response,
        string $name,
        string $value,
        int $expiresAt,
        Config $config,
        bool $httpOnly = true
    ): ResponseInterface {
        return self::setRaw($response, $name, $value, $expiresAt, $config->secureCookies(), $httpOnly);
    }

    public static function setRaw(
        ResponseInterface $response,
        string $name,
        string $value,
        int $expiresAt,
        bool $secure,
        bool $httpOnly = true
    ): ResponseInterface {
        $parts = [
            $name . '=' . rawurlencode($value),
            'Expires=' . gmdate('D, d M Y H:i:s', $expiresAt) . ' GMT',
            'Max-Age=' . max(0, $expiresAt - time()),
            'Path=/',
        ];
        if ($secure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        $parts[] = 'SameSite=Lax';

        return $response->withAddedHeader('Set-Cookie', implode('; ', $parts));
    }

    public static function clear(
        ResponseInterface $response,
        string $name,
        Config $config,
        bool $httpOnly = true
    ): ResponseInterface {
        return self::set($response, $name, '', time() - 3600, $config, $httpOnly);
    }

    public static function clearRaw(
        ResponseInterface $response,
        string $name,
        bool $secure,
        bool $httpOnly = true
    ): ResponseInterface {
        return self::setRaw($response, $name, '', time() - 3600, $secure, $httpOnly);
    }
}
