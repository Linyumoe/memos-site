<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Schema migrations run automatically on the first request; no CLI is required.
 */
final class Migrator
{
    public function __construct(private PDO $pdo)
    {
    }

    public function migrate(): void
    {
        $lockFile = $this->pdo->query('PRAGMA database_list')->fetch();
        $dbFile = is_array($lockFile) && isset($lockFile['file']) && $lockFile['file'] !== '' ? $lockFile['file'] : null;
        $handle = null;
        if ($dbFile !== null) {
            $handle = @fopen($dbFile . '.migrate.lock', 'c');
            if ($handle !== false) {
                @flock($handle, LOCK_EX);
            } else {
                $handle = null;
            }
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version TEXT PRIMARY KEY,
                    applied_at TEXT NOT NULL
                )'
            );

            $applied = [];
            foreach ($this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) as $version) {
                $applied[(string) $version] = true;
            }

            foreach ($this->migrations() as $version => $statements) {
                if (isset($applied[$version])) {
                    continue;
                }
                $this->pdo->beginTransaction();
                try {
                    foreach ($statements as $sql) {
                        $this->pdo->exec($sql);
                    }
                    $stmt = $this->pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
                    $stmt->execute([$version, Clock::now()]);
                    $this->pdo->commit();
                } catch (Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            }
        } finally {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function migrations(): array
    {
        return [
            '001_initial' => [
                "CREATE TABLE users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    display_name TEXT NOT NULL,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('owner', 'user')),
                    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'disabled')),
                    must_change_password INTEGER NOT NULL DEFAULT 0,
                    storage_quota_bytes INTEGER NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    last_login_at TEXT NULL
                )",
                // Exactly one owner can ever exist: concurrent/repeated installs
                // can only create a single owner (installation safety net).
                "CREATE UNIQUE INDEX idx_users_single_owner ON users(role) WHERE role = 'owner'",
                "CREATE TABLE sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    token_hash TEXT NOT NULL UNIQUE,
                    created_at TEXT NOT NULL,
                    last_seen_at TEXT NOT NULL,
                    expires_at TEXT NOT NULL,
                    revoked_at TEXT NULL
                )",
                'CREATE INDEX idx_sessions_user ON sessions(user_id)',
                'CREATE INDEX idx_sessions_expires ON sessions(expires_at)',
                "CREATE TABLE memos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    content TEXT NOT NULL,
                    visibility TEXT NOT NULL DEFAULT 'public' CHECK (visibility IN ('public', 'login', 'private')),
                    pinned INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )",
                'CREATE INDEX idx_memos_created ON memos(created_at DESC)',
                'CREATE INDEX idx_memos_pinned_created ON memos(pinned, created_at)',
                'CREATE INDEX idx_memos_user_created ON memos(user_id, created_at)',
                'CREATE INDEX idx_memos_visibility_created ON memos(visibility, created_at)',
                "CREATE TABLE memo_images (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    memo_id INTEGER NULL REFERENCES memos(id) ON DELETE CASCADE,
                    storage_scope TEXT NOT NULL DEFAULT 'public' CHECK (storage_scope IN ('public', 'private')),
                    base_key TEXT NOT NULL UNIQUE,
                    mime TEXT NOT NULL,
                    width INTEGER NOT NULL,
                    height INTEGER NOT NULL,
                    dominant_color TEXT NOT NULL,
                    size_bytes INTEGER NOT NULL,
                    medium_size_bytes INTEGER NOT NULL,
                    thumb_size_bytes INTEGER NOT NULL,
                    created_at TEXT NOT NULL
                )",
                'CREATE INDEX idx_memo_images_memo ON memo_images(memo_id)',
                'CREATE INDEX idx_memo_images_user_created ON memo_images(user_id, created_at)',
                'CREATE INDEX idx_memo_images_scope ON memo_images(storage_scope)',
                "CREATE TABLE reactions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    memo_id INTEGER NOT NULL REFERENCES memos(id) ON DELETE CASCADE,
                    emoji TEXT NOT NULL,
                    actor_key TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    UNIQUE (memo_id, emoji, actor_key)
                )",
                'CREATE INDEX idx_reactions_memo ON reactions(memo_id)',
                "CREATE TABLE settings (
                    key TEXT PRIMARY KEY,
                    value TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )",
                "CREATE TABLE login_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip TEXT NOT NULL,
                    username TEXT NULL,
                    success INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL
                )",
                'CREATE INDEX idx_login_attempts_ip_created ON login_attempts(ip, created_at)',
                "CREATE TABLE rate_limits (
                    key TEXT PRIMARY KEY,
                    window_start INTEGER NOT NULL,
                    count INTEGER NOT NULL
                )",
                "CREATE TABLE admin_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NULL,
                    action TEXT NOT NULL,
                    detail TEXT NOT NULL DEFAULT '',
                    ip TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL
                )",
                "CREATE TRIGGER users_protect_last_owner_delete
                 BEFORE DELETE ON users
                 WHEN OLD.role = 'owner'
                  AND (SELECT COUNT(*) FROM users WHERE role = 'owner' AND id != OLD.id) = 0
                 BEGIN
                   SELECT RAISE(ABORT, 'last_owner_protected');
                 END",
                "CREATE TRIGGER users_protect_last_owner_update
                 BEFORE UPDATE OF role, status ON users
                 WHEN OLD.role = 'owner'
                  AND (SELECT COUNT(*) FROM users WHERE role = 'owner' AND status = 'active' AND id != OLD.id) = 0
                  AND (NEW.role != 'owner' OR NEW.status != 'active')
                 BEGIN
                   SELECT RAISE(ABORT, 'last_owner_protected');
                 END",
            ],
            // SPEC v1.10: titles/user_titles + users.title_id/avatar_key columns are
            // created in M1 as a read-only reservation (full title features in M3,
            // custom avatar upload in M2).
            '002_m1_titles_and_avatars' => [
                "CREATE TABLE titles (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    color TEXT NOT NULL DEFAULT 'auto' CHECK (color IN ('auto', 'primary', 'secondary', 'tertiary', 'rose', 'amber', 'emerald', 'sky', 'violet')),
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )",
                "CREATE TABLE user_titles (
                    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    title_id INTEGER NOT NULL REFERENCES titles(id) ON DELETE CASCADE,
                    granted_at TEXT NOT NULL,
                    granted_by INTEGER NULL,
                    PRIMARY KEY (user_id, title_id)
                )",
                'CREATE INDEX idx_user_titles_title ON user_titles(title_id)',
                'ALTER TABLE users ADD COLUMN avatar_key TEXT NULL',
                'ALTER TABLE users ADD COLUMN avatar_updated_at TEXT NULL',
                "ALTER TABLE users ADD COLUMN title_id INTEGER NULL REFERENCES titles(id) ON DELETE SET NULL",
            ],
        ];
    }
}
