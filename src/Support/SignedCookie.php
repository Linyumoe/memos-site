<?php

declare(strict_types=1);

namespace App\Support;

final class SignedCookie
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function encode(array $payload, Config $config): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encoded, $config->sessionSecret());
        return $encoded . '.' . $signature;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function decode(?string $value, Config $config): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $parts = explode('.', $value, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $signature] = $parts;
        $expected = hash_hmac('sha256', $encoded, $config->sessionSecret());
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }
}
