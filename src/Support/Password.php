<?php

declare(strict_types=1);

namespace App\Support;

final class Password
{
    public static function algo(): string|int
    {
        if (defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true)) {
            return PASSWORD_ARGON2ID;
        }
        return PASSWORD_DEFAULT;
    }

    public static function hash(string $plain): string
    {
        $hash = password_hash($plain, self::algo());
        if ($hash === false) {
            throw new \RuntimeException('Password hashing failed.');
        }
        return $hash;
    }

    public static function verify(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }

    /**
     * Returns an error message or null when valid.
     * 8-72 characters, never silently truncated (bcrypt byte limit included).
     */
    public static function validate(string $plain): ?string
    {
        $chars = mb_strlen($plain, 'UTF-8');
        $bytes = strlen($plain);
        if ($chars < 8) {
            return '密码至少需要 8 个字符';
        }
        if ($chars > 72 || $bytes > 72) {
            return '密码不能超过 72 个字符';
        }
        return null;
    }

    public static function generateTemporary(int $length = 16): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}
