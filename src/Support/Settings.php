<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

final class Settings
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public const DEFAULTS = [
        'site_title' => '碎片笔记',
        'site_subtitle' => '记录一闪而过的想法',
        'footer_note' => '',
        'icp_number' => '',
        'police_number' => '',
        'registration_open' => '1',
        'allow_anon_reactions' => '1',
        'allow_indexing' => '0',
        'default_theme' => 'system',
        'default_seed_color' => '#6750A4',
        'allow_theme_switch' => '1',
        'default_user_quota_bytes' => '209715200',
        'media_rate_per_min' => '60',
        'media_rate_per_10min' => '600',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $this->cache)) {
            $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            $this->cache[$key] = $value === false ? null : (string) $value;
        }
        $value = $this->cache[$key];
        if ($value === null) {
            return $default ?? (self::DEFAULTS[$key] ?? null);
        }
        return $value;
    }

    public function bool(string $key): bool
    {
        return $this->get($key) === '1';
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $all = self::DEFAULTS;
        foreach ($this->pdo->query('SELECT key, value FROM settings') as $row) {
            $all[(string) $row['key']] = (string) $row['value'];
            $this->cache[(string) $row['key']] = (string) $row['value'];
        }
        return $all;
    }

    public function set(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
        );
        $stmt->execute([$key, $value, Clock::now()]);
        $this->cache[$key] = $value;
    }

    public function registrationOpen(): bool
    {
        return $this->bool('registration_open');
    }
}
