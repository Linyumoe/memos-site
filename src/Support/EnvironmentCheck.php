<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Environment self-check shown by the /install wizard (and testable with
 * simulated values through $overrides).
 */
final class EnvironmentCheck
{
    /** @var list<string> */
    public const REQUIRED_EXTENSIONS = ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl'];

    public const NGINX_SNIPPET = <<<'NGINX'
# Nginx / 不读取 .htaccess 的服务器：在站点 server 块中添加
location ~ ^/(?:data|src|templates|vendor|tests|\.git|\.github)(?:/|$) {
    deny all;
}
location ~ /\.(?!well-known) {
    deny all;
}
location ~ ^/(?:composer\.(?:json|lock)|README\.md|SPEC\.md)$ {
    deny all;
}
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
NGINX;

    /**
     * @param array<string, mixed> $overrides keys: php_version_id, php_version, extensions, gd_webp, imagick, data_writable, server_software
     * @return array{
     *   ok: bool,
     *   blocking: list<string>,
     *   warnings: list<string>,
     *   checks: list<array{label: string, status: string, detail: string}>,
     *   server: array{software: string, htaccess: bool, nginx_snippet: string}
     * }
     */
    public static function evaluate(string $basePath, array $overrides = []): array
    {
        $basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $blocking = [];
        $warnings = [];
        $checks = [];

        $versionId = (int) ($overrides['php_version_id'] ?? PHP_VERSION_ID);
        $versionText = (string) ($overrides['php_version'] ?? PHP_VERSION);
        if ($versionId >= 80200) {
            $checks[] = ['label' => 'PHP 版本', 'status' => 'ok', 'detail' => $versionText . '（要求 ≥ 8.2）'];
        } else {
            $message = 'PHP 版本过低：当前 ' . $versionText . '，需要 PHP 8.2 或更高版本';
            $blocking[] = $message;
            $checks[] = ['label' => 'PHP 版本', 'status' => 'error', 'detail' => $message];
        }

        $loaded = $overrides['extensions'] ?? self::loadedExtensions();
        $loaded = array_map(static fn ($e): string => strtolower((string) $e), (array) $loaded);
        $missing = [];
        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            if (!in_array($extension, $loaded, true)) {
                $missing[] = $extension;
            }
        }
        if ($missing === []) {
            $checks[] = ['label' => '必需扩展', 'status' => 'ok', 'detail' => implode('、', self::REQUIRED_EXTENSIONS) . ' 已启用'];
        } else {
            $message = '缺少必需扩展：' . implode('、', $missing) . '（需要 ' . implode('、', self::REQUIRED_EXTENSIONS) . '）';
            $blocking[] = $message;
            $checks[] = ['label' => '必需扩展', 'status' => 'error', 'detail' => $message];
        }

        $gdWebp = array_key_exists('gd_webp', $overrides)
            ? (bool) $overrides['gd_webp']
            : (extension_loaded('gd') && function_exists('imagewebp'));
        $imagick = array_key_exists('imagick', $overrides)
            ? (bool) $overrides['imagick']
            : extension_loaded('imagick');
        if ($gdWebp || $imagick) {
            $detail = $gdWebp ? 'GD（含 WebP）已启用' : 'Imagick 已启用';
            $checks[] = ['label' => '图片处理（M2 起需要）', 'status' => 'ok', 'detail' => $detail];
        } else {
            $message = '未检测到 GD（含 WebP）或 Imagick：M1 可正常安装，但 M2 起图片上传/缩略图功能将不可用，请提前在主机面板启用其中一个扩展';
            $warnings[] = $message;
            $checks[] = ['label' => '图片处理（M2 起需要）', 'status' => 'warn', 'detail' => $message];
        }

        $dataDir = $basePath . '/data';
        $configFile = $dataDir . '/config.php';
        if (array_key_exists('data_writable', $overrides)) {
            $dataWritable = (bool) $overrides['data_writable'];
            $dataDetail = $dataWritable ? 'data/ 可写' : 'data/ 目录不可写';
            if (!$dataWritable) {
                $blocking[] = 'data/ 目录不可写：请将站点根目录（或 data/ 目录）设为 Web 进程可写';
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'error', 'detail' => 'data/ 目录不可写'];
            } else {
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'ok', 'detail' => $dataDetail];
            }
        } elseif (is_dir($dataDir)) {
            $writable = is_writable($dataDir) && (!is_file($configFile) || is_writable($configFile));
            if ($writable) {
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'ok', 'detail' => 'data/ 已存在且可写'];
            } else {
                $message = 'data/ 目录不可写：请将站点根目录（或 data/ 目录）设为 Web 进程可写';
                $blocking[] = $message;
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'error', 'detail' => $message];
            }
        } else {
            $writable = is_dir($basePath) && is_writable($basePath);
            if ($writable) {
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'ok', 'detail' => '站点根目录可写，安装时将自动创建 data/'];
            } else {
                $message = '无法创建 data/ 目录：站点根目录不可写，请先在面板中创建可写的 data/ 目录';
                $blocking[] = $message;
                $checks[] = ['label' => 'data/ 目录可写', 'status' => 'error', 'detail' => $message];
            }
        }

        $software = trim((string) ($overrides['server_software'] ?? ($_SERVER['SERVER_SOFTWARE'] ?? '')));
        $displaySoftware = $software !== '' ? $software : '未知（可能是 PHP 内置服务器）';
        $readsHtaccess = (bool) preg_match('/apache|litespeed/i', $software);
        if ($readsHtaccess) {
            $checks[] = ['label' => 'Web 服务器与访问保护', 'status' => 'ok', 'detail' => $displaySoftware . '：会读取 .htaccess，安装时将写入 data/.htaccess 拒绝直接访问'];
        } else {
            $message = '当前服务器（' . $displaySoftware . '）可能不读取 .htaccess：请按 README 在站点配置中添加 Nginx 拒绝规则，保护 data/、src/、templates/、vendor/ 等目录';
            $warnings[] = $message;
            $checks[] = ['label' => 'Web 服务器与访问保护', 'status' => 'warn', 'detail' => $message];
        }

        return [
            'ok' => $blocking === [],
            'blocking' => $blocking,
            'warnings' => $warnings,
            'checks' => $checks,
            'server' => [
                'software' => $displaySoftware,
                'htaccess' => $readsHtaccess,
                'nginx_snippet' => self::NGINX_SNIPPET,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private static function loadedExtensions(): array
    {
        $list = get_loaded_extensions();
        if (extension_loaded('pdo_sqlite') && !in_array('pdo_sqlite', array_map('strtolower', $list), true)) {
            $list[] = 'pdo_sqlite';
        }
        return array_values(array_unique($list));
    }
}
