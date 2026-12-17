<?php

declare(strict_types=1);

use App\Application;
use App\Http\InstallHandler;
use App\Support\SecurityHeaders;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\ResponseEmitter;

/*
 * Site root front controller.
 *
 * - Apache / LiteSpeed: root .htaccess denies data/, src/, templates/, vendor/,
 *   tests/ and dotfiles, serves /assets/ directly and rewrites everything else here.
 * - PHP built-in server (CI): this file is also the router script. It serves
 *   existing /assets/* files and refuses direct access to sensitive paths.
 */

if (PHP_SAPI === 'cli-server') {
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($uriPath)) {
        $path = str_replace('\\', '/', $uriPath);
        if (
            preg_match('#^/assets/[A-Za-z0-9][A-Za-z0-9._/-]*$#', $path)
            && !str_contains($path, '..')
            && is_file(__DIR__ . $path)
        ) {
            return false; // let the built-in server serve static assets
        }
        if (
            preg_match('#^/(?:data|src|templates|vendor|tests|\.git|\.github)(?:/|$)#i', $path)
            || preg_match('#^/(?:composer\.(?:json|lock)|README\.md|SPEC\.md|\.htaccess|\.gitignore|\.env(?:\.example)?)(?:$)#i', $path)
            || preg_match('#/\.(?!well-known(?:/|$))#', $path)
        ) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo 'Forbidden';
            exit;
        }
    }
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$basePath = __DIR__;
require $basePath . '/vendor/autoload.php';

try {
    $request = ServerRequestFactory::createFromGlobals();
    $isHttps = $request->getUri()->getScheme() === 'https'
        || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

    $state = Application::detectInstallation($basePath);
    if (!$state['installed']) {
        $handler = new InstallHandler($basePath);
        $response = $handler->handle($request, $state['config']);
    } else {
        [$app, $config] = Application::boot($basePath, $state['config']);
        if ($config->isProduction() && str_starts_with($config->appUrl(), 'https://') && !$isHttps) {
            $target = $config->appUrl() . $request->getUri()->getPath();
            $query = $request->getUri()->getQuery();
            if ($query !== '') {
                $target .= '?' . $query;
            }
            $response = (new ResponseFactory())->createResponse(301)->withHeader('Location', $target);
        } else {
            $response = $app->handle($request);
        }
    }
    $response = SecurityHeaders::apply($response, $isHttps);
} catch (Throwable $e) {
    $logDir = $basePath . '/data/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents(
        $logDir . '/app.log',
        '[' . gmdate('c') . '] BOOT ERROR ' . get_class($e) . ': ' . $e->getMessage()
            . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n",
        FILE_APPEND | LOCK_EX
    );
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>500 · 服务器开小差了</title><link rel="stylesheet" href="/assets/app.css"></head>'
        . '<body><main class="error-page"><p class="error-code">500</p><h1>服务器开小差了</h1>'
        . '<p>服务暂时不可用，请稍后再试。</p></main></body></html>';
    exit;
}

$emitter = new ResponseEmitter();
$emitter->emit($response);
