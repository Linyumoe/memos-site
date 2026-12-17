<?php

declare(strict_types=1);

namespace App\Support;

final class Validator
{
    public const USERNAME_PATTERN = '/^[\p{Han}A-Za-z0-9_-]{2,20}$/u';

    public static function username(string $username): ?string
    {
        $username = trim($username);
        if ($username === '') {
            return '请输入用户名';
        }
        if (!preg_match(self::USERNAME_PATTERN, $username)) {
            return '用户名需为 2–20 位中英文、数字、下划线或连字符';
        }
        return null;
    }

    public static function displayName(string $name): ?string
    {
        $name = trim($name);
        if ($name === '') {
            return '显示名不能为空';
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            return '显示名不能包含控制字符或换行';
        }
        if (mb_strlen($name, 'UTF-8') > 30) {
            return '显示名不能超过 30 个字符';
        }
        return null;
    }
}
