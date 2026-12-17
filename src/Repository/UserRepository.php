<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class UserRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.*, t.name AS title_name, t.color AS title_color
             FROM users u LEFT JOIN titles t ON t.id = u.title_id
             WHERE u.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.*, t.name AS title_name, t.color AS title_color
             FROM users u LEFT JOIN titles t ON t.id = u.title_id
             WHERE u.username = ? COLLATE NOCASE LIMIT 1'
        );
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOwner(): ?array
    {
        $row = $this->pdo->query("SELECT * FROM users WHERE role = 'owner' ORDER BY id ASC LIMIT 1")->fetch();
        return is_array($row) ? $row : null;
    }

    public function create(
        string $username,
        string $displayName,
        string $passwordHash,
        string $role,
        string $now,
        int $mustChangePassword = 0
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (username, display_name, password_hash, role, status, must_change_password, created_at, updated_at)
             VALUES (?, ?, ?, ?, \'active\', ?, ?, ?)'
        );
        $stmt->execute([$username, $displayName, $passwordHash, $role, $mustChangePassword, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateDisplayName(int $id, string $displayName, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET display_name = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$displayName, $now, $id]);
    }

    public function updatePassword(int $id, string $passwordHash, string $now, bool $mustChangePassword): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([$passwordHash, $mustChangePassword ? 1 : 0, $now, $id]);
    }

    public function updatePasswordHashOnly(int $id, string $passwordHash, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$passwordHash, $now, $id]);
    }

    public function touchLastLogin(int $id, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
        $stmt->execute([$now, $id]);
    }

    public function setStatus(int $id, string $status, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET status = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$status, $now, $id]);
    }

    public function setQuota(int $id, ?int $quotaBytes, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET storage_quota_bytes = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$quotaBytes, $now, $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE id = ?');
        $stmt->execute([$id]);
    }
}
