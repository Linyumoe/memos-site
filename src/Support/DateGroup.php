<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

final class DateGroup
{
    public const DEFAULT_TIMEZONE = 'Asia/Shanghai';

    public static function resolveTimezone(?string $cookieTimezone): string
    {
        if (is_string($cookieTimezone) && $cookieTimezone !== '') {
            try {
                new DateTimeZone($cookieTimezone);
                return $cookieTimezone;
            } catch (\Throwable) {
                // fall through to default
            }
        }
        return self::DEFAULT_TIMEZONE;
    }

    /**
     * @param list<array<string, mixed>> $memos
     * @return list<array{key: string, label: string, memos: list<array<string, mixed>>}>
     */
    public static function group(array $memos, string $timezone): array
    {
        $tz = new DateTimeZone($timezone);
        $now = new DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $yesterday = $now->modify('-1 day')->format('Y-m-d');
        $groups = [];
        foreach ($memos as $memo) {
            $dt = (new DateTimeImmutable((string) $memo['created_at'], new DateTimeZone('UTC')))->setTimezone($tz);
            $key = $dt->format('Y-m-d');
            if (!isset($groups[$key])) {
                $label = self::label($key, $dt, $today, $yesterday);
                $groups[$key] = ['key' => $key, 'label' => $label, 'memos' => []];
            }
            $groups[$key]['memos'][] = $memo;
        }
        return array_values($groups);
    }

    private static function label(string $key, DateTimeImmutable $dt, string $today, string $yesterday): string
    {
        if ($key === $today) {
            return '今天';
        }
        if ($key === $yesterday) {
            return '昨天';
        }
        $nowYear = (int) (new DateTimeImmutable('now', $dt->getTimezone()))->format('Y');
        if ((int) $dt->format('Y') === $nowYear) {
            return $dt->format('n月j日');
        }
        return $dt->format('Y年n月j日');
    }

    public static function relative(string $utc): string
    {
        $ts = Clock::timestamp($utc);
        $diff = time() - $ts;
        if ($diff < 60) {
            return '刚刚';
        }
        if ($diff < 3600) {
            return intdiv($diff, 60) . ' 分钟前';
        }
        if ($diff < 86400) {
            return intdiv($diff, 3600) . ' 小时前';
        }
        if ($diff < 7 * 86400) {
            return intdiv($diff, 86400) . ' 天前';
        }
        return self::absoluteDate($utc, self::DEFAULT_TIMEZONE);
    }

    public static function absolute(string $utc, string $timezone = self::DEFAULT_TIMEZONE): string
    {
        $dt = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($timezone));
        return $dt->format('Y-m-d H:i:s');
    }

    public static function absoluteDate(string $utc, string $timezone = self::DEFAULT_TIMEZONE): string
    {
        $dt = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($timezone));
        return $dt->format('Y-m-d');
    }

    public static function iso(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}
