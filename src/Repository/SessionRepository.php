<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class SessionRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function create(int $userId, string $tokenHash, string $createdAt, string $expiresAt): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sessions (user_id, token_hash, created_at, last_seen_at, expires_at, revoked_at)
             VALUES (?, ?, ?, ?, ?, NULL)'
        );
        $stmt->execute([$userId, $tokenHash, $createdAt, $createdAt, $expiresAt]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Session joined with its user row (single lookup for every authenticated request).
     *
     * @return array<string, mixed>|null
     */
    public function findByTokenHash(string $tokenHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id AS session_id, s.user_id AS session_user_id, s.expires_at, s.revoked_at,
                    s.last_seen_at, s.created_at AS session_created_at,
                    u.id, u.username, u.display_name, u.password_hash, u.role, u.status,
                    u.must_change_password, u.storage_quota_bytes, u.avatar_key, u.avatar_updated_at,
                    u.title_id, t.name AS title_name, t.color AS title_color,
                    u.created_at, u.updated_at, u.last_login_at
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             LEFT JOIN titles t ON t.id = u.title_id
             WHERE s.token_hash = ?
             LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function touch(int $sessionId, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE sessions SET last_seen_at = ? WHERE id = ?');
        $stmt->execute([$now, $sessionId]);
    }

    public function revokeByTokenHash(string $tokenHash, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE sessions SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL');
        $stmt->execute([$now, $tokenHash]);
    }

    public function revokeAllForUser(int $userId, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL');
        $stmt->execute([$now, $userId]);
    }

    public function revokeAllForUserExcept(int $userId, int $keepSessionId, string $now): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sessions SET revoked_at = ? WHERE user_id = ? AND id != ? AND revoked_at IS NULL'
        );
        $stmt->execute([$now, $userId, $keepSessionId]);
    }

    public function deleteExpired(string $before): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM sessions WHERE expires_at < ? OR (revoked_at IS NOT NULL AND revoked_at < ?)'
        );
        $stmt->execute([$before, $before]);
    }
}
