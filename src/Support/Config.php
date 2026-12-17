<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final class Config
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(private array $values)
    {
    }

    public static function fromBasePath(string $basePath): self
    {
        $basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $appEnv = strtolower((string) Env::get('APP_ENV', 'production'));
        $appUrl = (string) Env::get('APP_URL', '');
        if ($appUrl === '') {
            if ($appEnv === 'production') {
                throw new RuntimeException('APP_URL is not configured.');
            }
            $appUrl = 'http://127.0.0.1:8080';
        }
        $appUrl = rtrim($appUrl, '/');

        $secret = (string) Env::get('SESSION_SECRET', '');
        if (strlen($secret) < 32) {
            throw new RuntimeException('SESSION_SECRET is missing or shorter than 32 characters.');
        }

        $rawDbPath = trim((string) Env::get('DB_PATH', ''));
        if ($rawDbPath === '') {
            $dataDir = $basePath . '/data';
            $dbPath = $dataDir . '/app.sqlite';
        } else {
            $rawDbPath = str_replace('\\', '/', $rawDbPath);
            $isAbsolute = str_starts_with($rawDbPath, '/') || (bool) preg_match('#^[A-Za-z]:/#', $rawDbPath);
            $dbPath = $isAbsolute ? $rawDbPath : $basePath . '/' . ltrim($rawDbPath, '/');
            $dataDir = dirname($dbPath);
        }

        self::ensureDirectory($dataDir);
        self::ensureDirectory($dataDir . '/logs');
        self::protectDirectory($dataDir);

        return new self([
            'base_path' => $basePath,
            'data_dir' => $dataDir,
            'db_path' => $dbPath,
            'app_env' => $appEnv,
            'app_url' => $appUrl,
            'session_secret' => $secret,
            'setup_token' => (string) Env::get('SETUP_TOKEN', ''),
            'owner_recovery_token' => (string) Env::get('OWNER_RECOVERY_TOKEN', ''),
            'trusted_proxy' => trim((string) Env::get('TRUSTED_PROXY', '')),
        ]);
    }

    public function basePath(): string
    {
        return (string) $this->values['base_path'];
    }

    public function dataDir(): string
    {
        return (string) $this->values['data_dir'];
    }

    public function dbPath(): string
    {
        return (string) $this->values['db_path'];
    }

    public function appEnv(): string
    {
        return (string) $this->values['app_env'];
    }

    public function isProduction(): bool
    {
        return $this->values['app_env'] === 'production';
    }

    public function appUrl(): string
    {
        return (string) $this->values['app_url'];
    }

    public function sessionSecret(): string
    {
        return (string) $this->values['session_secret'];
    }

    public function setupToken(): string
    {
        return (string) $this->values['setup_token'];
    }

    public function ownerRecoveryToken(): string
    {
        return (string) $this->values['owner_recovery_token'];
    }

    public function trustedProxy(): string
    {
        return (string) $this->values['trusted_proxy'];
    }

    public function secureCookies(): bool
    {
        return str_starts_with(strtolower($this->appUrl()), 'https://');
    }

    public function logFile(): string
    {
        return $this->dataDir() . '/logs/app.log';
    }

    private static function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create data directory.');
        }
    }

    /**
     * If the data directory ever ends up inside a document root, deny direct web access.
     */
    private static function protectDirectory(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';
        if (is_file($htaccess)) {
            return;
        }
        $contents = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
            . "Options -Indexes\n";
        @file_put_contents($htaccess, $contents);
    }
}
