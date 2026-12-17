<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Fixed-window rate limiting backed by SQLite (rate_limits table).
 */
final class RateLimiter
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{allowed: bool, retry_after: int, count: int}
     */
    public function hit(string $key, int $maxAttempts, int $windowSeconds): array
    {
        $now = time();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $this->pdo->prepare('SELECT window_start, count FROM rate_limits WHERE key = ?');
            $stmt->execute([$key]);
            $row = $stmt->fetch();
            if (!is_array($row) || (int) $row['window_start'] <= $now - $windowSeconds) {
                $windowStart = $now;
                $count = 1;
                $upsert = $this->pdo->prepare(
                    'INSERT INTO rate_limits (key, window_start, count) VALUES (?, ?, ?)
                     ON CONFLICT(key) DO UPDATE SET window_start = excluded.window_start, count = excluded.count'
                );
                $upsert->execute([$key, $windowStart, $count]);
                $retryAfter = $windowSeconds;
            } else {
                $windowStart = (int) $row['window_start'];
                $count = (int) $row['count'] + 1;
                $update = $this->pdo->prepare('UPDATE rate_limits SET count = ? WHERE key = ?');
                $update->execute([$count, $key]);
                $retryAfter = max(1, $windowStart + $windowSeconds - $now);
            }
            $this->pdo->exec('COMMIT');
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            } else {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (Throwable) {
                    // ignore
                }
            }
            throw $e;
        }

        return [
            'allowed' => $count <= $maxAttempts,
            'retry_after' => $retryAfter,
            'count' => $count,
        ];
    }
}
