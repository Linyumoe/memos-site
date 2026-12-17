<?php

declare(strict_types=1);

namespace App\Domain;

final class MemoVisibility
{
    public const PUBLIC = 'public';
    public const LOGIN = 'login';
    public const PRIVATE = 'private';

    public const ALL = [self::PUBLIC, self::LOGIN, self::PRIVATE];

    public static function isValid(string $visibility): bool
    {
        return in_array($visibility, self::ALL, true);
    }

    public static function label(string $visibility): string
    {
        return match ($visibility) {
            self::PUBLIC => '公开',
            self::LOGIN => '仅登录',
            self::PRIVATE => '仅自己',
            default => '公开',
        };
    }

    /**
     * The single visibility scope helper. Every query touching memos (timeline,
     * permalink, profile, search, tag filter, future RSS / reactions / API) MUST
     * reuse this condition instead of hand-writing visibility filters.
     *
     * @return array{0: string, 1: list<int>} [sqlCondition, params]
     */
    public static function visibleTo(?int $viewerId, string $alias = 'm'): array
    {
        if ($viewerId === null) {
            return ["{$alias}.visibility = 'public'", []];
        }
        return [
            "({$alias}.visibility IN ('public', 'login') OR ({$alias}.visibility = 'private' AND {$alias}.user_id = ?))",
            [$viewerId],
        ];
    }

    /**
     * In-memory equivalent of visibleTo() for a single already-loaded memo row.
     *
     * @param array<string, mixed> $memo
     */
    public static function canSee(array $memo, ?int $viewerId): bool
    {
        $visibility = (string) ($memo['visibility'] ?? self::PRIVATE);
        if ($visibility === self::PUBLIC) {
            return true;
        }
        if ($viewerId === null) {
            return false;
        }
        if ($visibility === self::LOGIN) {
            return true;
        }
        if ($visibility === self::PRIVATE) {
            return (int) ($memo['user_id'] ?? 0) === $viewerId;
        }
        return false;
    }
}
