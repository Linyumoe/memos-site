<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SessionRepository;
use App\Repository\UserRepository;
use App\Support\Clock;
use App\Support\Config;
use App\Support\Database;
use App\Support\Migrator;
use App\Support\Password;
use App\Support\Settings;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Performs the one-time installation: writes data/config.php (with a random
 * session_secret), writes data/.htaccess, migrates SQLite, creates the owner
 * account and a logged-in session. Concurrent requests are serialized with a
 * lock file and database constraints (single-owner unique index).
 */
final class InstallService
{
    public function __construct(private string $basePath)
    {
    }

    /**
     * @return array{ok: bool, status: int, error?: string, token?: string, expires_at?: string, config?: Config}
     */
    public function install(string $siteUrl, string $username, string $displayName, string $password): array
    {
        $basePath = rtrim(str_replace('\\', '/', $this->basePath), '/');
        $dataDir = $basePath . '/data';
        if (!is_dir($dataDir) && !@mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
            return ['ok' => false, 'status' => 500, 'error' => '无法创建 data/ 目录，请检查站点根目录写入权限'];
        }
        if (!is_writable($dataDir)) {
            return ['ok' => false, 'status' => 500, 'error' => 'data/ 目录不可写，请调整权限后重试'];
        }

        $lock = @fopen($dataDir . '/.install.lock', 'c');
        if ($lock === false) {
            return ['ok' => false, 'status' => 500, 'error' => '无法创建安装锁文件'];
        }
        if (!@flock($lock, LOCK_EX)) {
            @fclose($lock);
            return ['ok' => false, 'status' => 500, 'error' => '无法获取安装锁'];
        }

        try {
            $existingConfig = Config::load($basePath);
            if ($existingConfig !== null && $this->hasOwner($existingConfig)) {
                return ['ok' => false, 'status' => 404, 'error' => '站点已完成安装'];
            }
            if (!is_dir($baseDir = $dataDir . '/logs') && !@mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
                return ['ok' => false, 'status' => 500, 'error' => '无法创建 data/logs 目录'];
            }
            self::writeDataHtaccess($dataDir);

            $dbPath = $dataDir . '/app.sqlite';
            if (is_file($dbPath) && $this->databaseHasOwner($dbPath)) {
                return ['ok' => false, 'status' => 409, 'error' => 'data/ 中已存在站长账号但缺少配置；请删除整个 data/ 目录后重新安装'];
            }

            $values = [
                'app_env' => 'production',
                'app_url' => $siteUrl,
                'session_secret' => bin2hex(random_bytes(32)),
                'recovery_token' => '',
                'trusted_proxy' => '',
            ];
            self::writeConfig($dataDir . '/config.php', $values);
            $config = Config::fromValues($basePath, $values);

            $pdo = Database::connect($config->dbPath());
            (new Migrator($pdo))->migrate();

            $users = new UserRepository($pdo);
            $sessions = new SessionRepository($pdo);
            $settings = new Settings($pdo);
            $auth = new AuthService($pdo, $config, $settings, $users, $sessions);

            $now = Clock::now();
            $passwordHash = Password::hash($password);

            $pdo->exec('BEGIN IMMEDIATE');
            $ownerId = null;
            try {
                $ownerCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn();
                if ($ownerCount > 0) {
                    $pdo->exec('ROLLBACK');
                    return ['ok' => false, 'status' => 404, 'error' => '站点已完成安装'];
                }
                $ownerId = $users->create($username, $displayName, $passwordHash, 'owner', $now);
                $pdo->exec('COMMIT');
            } catch (Throwable $e) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable) {
                    // ignore
                }
                if ($this->isUniqueViolation($e)) {
                    return ['ok' => false, 'status' => 409, 'error' => '站点已完成安装，或用户名已被占用'];
                }
                throw $e;
            }

            $session = $auth->createSession((int) $ownerId, true);

            return [
                'ok' => true,
                'status' => 200,
                'token' => $session['token'],
                'expires_at' => $session['expires_at'],
                'config' => $config,
            ];
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    public function hasOwner(Config $config): bool
    {
        if (!is_file($config->dbPath())) {
            return false;
        }
        return $this->databaseHasOwner($config->dbPath());
    }

    private function databaseHasOwner(string $dbPath): bool
    {
        try {
            $pdo = new PDO('sqlite:' . $dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $count = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn();
            return $count > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, string> $values
     */
    private static function writeConfig(string $file, array $values): void
    {
        $php = "<?php\n\n// Generated by the /install wizard. Do not commit this file.\nreturn "
            . var_export($values, true) . ";\n";
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 data/config.php');
        }
        @chmod($tmp, 0640);
        if (is_file($file) && DIRECTORY_SEPARATOR === '\\') {
            @unlink($file);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('无法保存 data/config.php');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    private static function writeDataHtaccess(string $dataDir): void
    {
        $file = $dataDir . '/.htaccess';
        if (is_file($file)) {
            return;
        }
        $contents = "# Deny all direct web access to runtime data (config, database, uploads).\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            . "Options -Indexes\n";
        @file_put_contents($file, $contents, LOCK_EX);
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
