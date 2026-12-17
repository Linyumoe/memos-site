<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SessionRepository;
use App\Repository\UserRepository;
use App\Support\Clock;
use App\Support\Config;
use App\Support\Password;
use App\Support\Settings;
use App\Support\Validator;
use PDO;
use PDOException;
use Throwable;

final class AuthService
{
    public const SESSION_LIFETIME = 2592000; // 30 days absolute
    public const MAX_LOGIN_FAILURES = 5;
    public const LOGIN_LOCK_SECONDS = 900; // 15 minutes

    public function __construct(
        private PDO $pdo,
        private Config $config,
        private Settings $settings,
        private UserRepository $users,
        private SessionRepository $sessions
    ) {
    }

    public function usersCount(): int
    {
        return $this->users->count();
    }

    public function registrationOpen(): bool
    {
        return $this->settings->registrationOpen();
    }

    public function setupTokenConfigured(): bool
    {
        return strlen($this->config->setupToken()) >= 24;
    }

    /**
     * Resolve the logged-in user from a raw session cookie token.
     * Always re-reads role/status from the database; never trusts cached claims.
     *
     * @return array<string, mixed>|null
     */
    public function userFromToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $row = $this->sessions->findByTokenHash(hash('sha256', $token));
        if ($row === null) {
            return null;
        }
        if ($row['revoked_at'] !== null) {
            return null;
        }
        $now = Clock::now();
        if (strcmp((string) $row['expires_at'], $now) <= 0) {
            return null;
        }
        if ((string) $row['status'] !== 'active') {
            return null;
        }
        if (strcmp((string) $row['last_seen_at'], Clock::plusSeconds($now, -60)) <= 0) {
            $this->sessions->touch((int) $row['session_id'], $now);
        }
        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'display_name' => (string) $row['display_name'],
            'role' => (string) $row['role'],
            'status' => (string) $row['status'],
            'must_change_password' => (int) $row['must_change_password'],
            'created_at' => (string) $row['created_at'],
            'session_id' => (int) $row['session_id'],
            'session_expires_at' => (string) $row['expires_at'],
        ];
    }

    /**
     * @return array{token: string, expires_at: string}
     */
    public function createSession(int $userId, bool $isLogin = true): array
    {
        $now = Clock::now();
        $token = bin2hex(random_bytes(32));
        $expiresAt = Clock::plusSeconds($now, self::SESSION_LIFETIME);
        $this->sessions->create($userId, hash('sha256', $token), $now, $expiresAt);
        if ($isLogin) {
            $this->users->touchLastLogin($userId, $now);
        }
        // Opportunistic cleanup of long-expired / long-revoked sessions.
        $this->sessions->deleteExpired(Clock::plusSeconds($now, -7 * 86400));
        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    public function logout(?string $token): void
    {
        if ($token === null || $token === '') {
            return;
        }
        $this->sessions->revokeByTokenHash(hash('sha256', $token), Clock::now());
    }

    /**
     * @return array{ok: bool, status: int, error?: string, retry_after?: int, token?: string, expires_at?: string, must_change?: bool}
     */
    public function login(string $username, string $password, string $ip): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return ['ok' => false, 'status' => 422, 'error' => '请输入用户名和密码'];
        }

        $lockSeconds = $this->loginLockRemaining($ip);
        if ($lockSeconds !== null) {
            return [
                'ok' => false,
                'status' => 429,
                'error' => '登录失败次数过多，请稍后再试',
                'retry_after' => $lockSeconds,
            ];
        }

        $user = $this->users->findByUsername($username);
        $verified = $user !== null && Password::verify($password, (string) $user['password_hash']);
        if (!$verified) {
            $this->recordLoginAttempt($ip, mb_substr($username, 0, 50, 'UTF-8'), false);
            return ['ok' => false, 'status' => 401, 'error' => '用户名或密码错误'];
        }
        if ((string) $user['status'] !== 'active') {
            return ['ok' => false, 'status' => 403, 'error' => '账号已被禁用，请联系站长'];
        }

        if (Password::needsRehash((string) $user['password_hash'])) {
            $this->users->updatePasswordHashOnly((int) $user['id'], Password::hash($password), Clock::now());
        }
        $this->recordLoginAttempt($ip, (string) $user['username'], true);
        $session = $this->createSession((int) $user['id'], true);

        return [
            'ok' => true,
            'status' => 200,
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
            'must_change' => (int) $user['must_change_password'] === 1,
        ];
    }

    /**
     * @return array{ok: bool, status: int, error?: string, token?: string, expires_at?: string, user_id?: int}
     */
    public function setup(string $username, string $password, string $passwordConfirm, string $setupToken): array
    {
        if ($this->users->count() > 0) {
            return ['ok' => false, 'status' => 404, 'error' => '站点已完成初始化'];
        }
        if (!$this->setupTokenConfigured()) {
            return ['ok' => false, 'status' => 422, 'error' => '服务器未配置有效的 SETUP_TOKEN（至少 24 位），无法初始化站点'];
        }
        if ($setupToken === '' || !hash_equals($this->config->setupToken(), $setupToken)) {
            return ['ok' => false, 'status' => 422, 'error' => '初始化口令不正确'];
        }

        $username = trim($username);
        $usernameError = Validator::username($username);
        if ($usernameError !== null) {
            return ['ok' => false, 'status' => 422, 'error' => $usernameError];
        }
        $passwordError = Password::validate($password);
        if ($passwordError !== null) {
            return ['ok' => false, 'status' => 422, 'error' => $passwordError];
        }
        if (!hash_equals($password, $passwordConfirm)) {
            return ['ok' => false, 'status' => 422, 'error' => '两次输入的密码不一致'];
        }

        $hash = Password::hash($password);
        $now = Clock::now();
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($this->users->count() > 0) {
                $this->pdo->exec('ROLLBACK');
                return ['ok' => false, 'status' => 409, 'error' => '站点已完成初始化'];
            }
            $userId = $this->users->create($username, $username, $hash, 'owner', $now);
            $this->pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // ignore
            }
            if ($this->isUniqueViolation($e)) {
                return ['ok' => false, 'status' => 422, 'error' => '该用户名已被使用'];
            }
            throw $e;
        }

        $session = $this->createSession($userId, true);
        return [
            'ok' => true,
            'status' => 200,
            'user_id' => $userId,
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
        ];
    }

    /**
     * @return array{ok: bool, status: int, error?: string, token?: string, expires_at?: string, user_id?: int}
     */
    public function register(string $username, string $password, string $passwordConfirm): array
    {
        if ($this->users->count() === 0) {
            return ['ok' => false, 'status' => 409, 'error' => '站点尚未初始化'];
        }
        if (!$this->settings->registrationOpen()) {
            return ['ok' => false, 'status' => 403, 'error' => '当前暂停注册'];
        }

        $username = trim($username);
        $usernameError = Validator::username($username);
        if ($usernameError !== null) {
            return ['ok' => false, 'status' => 422, 'error' => $usernameError];
        }
        $passwordError = Password::validate($password);
        if ($passwordError !== null) {
            return ['ok' => false, 'status' => 422, 'error' => $passwordError];
        }
        if (!hash_equals($password, $passwordConfirm)) {
            return ['ok' => false, 'status' => 422, 'error' => '两次输入的密码不一致'];
        }

        $hash = Password::hash($password);
        $now = Clock::now();
        try {
            $userId = $this->users->create($username, $username, $hash, 'user', $now);
        } catch (Throwable $e) {
            if ($this->isUniqueViolation($e)) {
                return ['ok' => false, 'status' => 422, 'error' => '该用户名已被使用'];
            }
            throw $e;
        }

        $session = $this->createSession($userId, true);
        return [
            'ok' => true,
            'status' => 200,
            'user_id' => $userId,
            'token' => $session['token'],
            'expires_at' => $session['expires_at'],
        ];
    }

    /**
     * @return array{ok: bool, status: int, error?: string, token?: string, expires_at?: string}
     */
    public function changePassword(
        int $userId,
        string $currentPassword,
        string $newPassword,
        string $newPasswordConfirm
    ): array {
        $user = $this->users->findById($userId);
        if ($user === null || (string) $user['status'] !== 'active') {
            return ['ok' => false, 'status' => 403, 'error' => '账号状态异常，无法修改密码'];
        }
        if (!Password::verify($currentPassword, (string) $user['password_hash'])) {
            return ['ok' => false, 'status' => 422, 'error' => '当前密码不正确'];
        }
        $passwordError = Password::validate($newPassword);
        if ($passwordError !== null) {
            return ['ok' => false, 'status' => 422, 'error' => $passwordError];
        }
        if (!hash_equals($newPassword, $newPasswordConfirm)) {
            return ['ok' => false, 'status' => 422, 'error' => '两次输入的新密码不一致'];
        }

        $hash = Password::hash($newPassword);
        $now = Clock::now();
        $this->pdo->beginTransaction();
        try {
            $this->users->updatePassword($userId, $hash, $now, false);
            // Revoke every existing session (including the current one), then rotate.
            $this->sessions->revokeAllForUser($userId, $now);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $session = $this->createSession($userId, false);
        return ['ok' => true, 'status' => 200, 'token' => $session['token'], 'expires_at' => $session['expires_at']];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function updateDisplayName(int $userId, string $displayName): array
    {
        $displayName = trim($displayName);
        $error = Validator::displayName($displayName);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $this->users->updateDisplayName($userId, $displayName, Clock::now());
        return ['ok' => true];
    }

    /**
     * Admin reset (used from M3 member management): random temp password, flag must_change,
     * revoke every session immediately.
     *
     * @return array{ok: bool, error?: string, temporary_password?: string}
     */
    public function resetUserPassword(int $userId): array
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            return ['ok' => false, 'error' => '用户不存在'];
        }
        $temporary = Password::generateTemporary(16);
        $now = Clock::now();
        $this->pdo->beginTransaction();
        try {
            $this->users->updatePassword($userId, Password::hash($temporary), $now, true);
            $this->sessions->revokeAllForUser($userId, $now);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['ok' => true, 'temporary_password' => $temporary];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function setUserStatus(int $userId, string $status): array
    {
        if (!in_array($status, ['active', 'disabled'], true)) {
            return ['ok' => false, 'error' => '无效的状态'];
        }
        $user = $this->users->findById($userId);
        if ($user === null) {
            return ['ok' => false, 'error' => '用户不存在'];
        }
        if ((string) $user['role'] === 'owner') {
            return ['ok' => false, 'error' => '不可禁用所有者账号'];
        }
        $now = Clock::now();
        $this->pdo->beginTransaction();
        try {
            $this->users->setStatus($userId, $status, $now);
            if ($status === 'disabled') {
                $this->sessions->revokeAllForUser($userId, $now);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['ok' => true];
    }

    /**
     * Returns remaining lock seconds, or null when the IP is not locked.
     */
    private function loginLockRemaining(string $ip): ?int
    {
        $now = time();
        $cutoff = Clock::fromUnix($now - self::LOGIN_LOCK_SECONDS);

        $stmt = $this->pdo->prepare('SELECT id FROM login_attempts WHERE ip = ? AND success = 1 ORDER BY id DESC LIMIT 1');
        $stmt->execute([$ip]);
        $lastSuccessId = $stmt->fetchColumn();

        $sql = 'SELECT COUNT(*) AS failures, MAX(created_at) AS last_failure
                FROM login_attempts
                WHERE ip = ? AND success = 0 AND created_at > ?';
        $params = [$ip, $cutoff];
        if ($lastSuccessId !== false) {
            $sql .= ' AND id > ?';
            $params[] = (int) $lastSuccessId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['failures'] < self::MAX_LOGIN_FAILURES || $row['last_failure'] === null) {
            return null;
        }
        $lockUntil = Clock::timestamp((string) $row['last_failure']) + self::LOGIN_LOCK_SECONDS;
        if ($lockUntil <= $now) {
            return null;
        }
        return $lockUntil - $now;
    }

    private function recordLoginAttempt(string $ip, string $username, bool $success): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO login_attempts (ip, username, success, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$ip, $username === '' ? null : $username, $success ? 1 : 0, Clock::now()]);
        if (random_int(1, 50) === 1) {
            // Opportunistic cleanup of very old attempts (no cron required).
            $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE created_at < ?');
            $stmt->execute([Clock::plusSeconds(Clock::now(), -7 * 86400)]);
        }
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        if ($e instanceof PDOException) {
            $code = (string) $e->getCode();
            $message = strtolower($e->getMessage());
            if ($code === '23000' || $code === '23505' || str_contains($message, 'unique constraint')) {
                return true;
            }
        }
        return false;
    }
}
