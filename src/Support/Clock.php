<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

final class Clock
{
    /** All database timestamps are stored as UTC "Y-m-d H:i:s". */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function fromUnix(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function timestamp(string $utc): int
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    }

    public static function plusSeconds(string $utc, int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', self::timestamp($utc) + $seconds);
    }
}
