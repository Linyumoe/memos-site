<?php

declare(strict_types=1);

use App\Application;
use App\Support\SecurityHeaders;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\ResponseEmitter;

if (PHP_SAPI === 'cli-server') {
    $uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($uriPath) && $uriPath !== '/' && is_file(__DIR__ . $uriPath)) {
        return false; // let the built-in server serve static assets
    }
}

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

try {
    [$app, $config] = Application::boot($basePath);
    $request = ServerRequestFactory::createFromGlobals();

    $isHttps = $request->getUri()->getScheme() === 'https'
        || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off');

    if ($config->isProduction() && str_starts_with($config->appUrl(), 'https://') && !$isHttps) {
        $target = $config->appUrl() . $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();
        if ($query !== '') {
            $target .= '?' . $query;
        }
        header('Location: ' . $target, true, 301);
        exit;
    }

    $response = $app->handle($request);
    $response = SecurityHeaders::apply($response, $config, $isHttps);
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
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>500 · 服务器开小差了</title><link rel="stylesheet" href="/assets/app.css"></head>'
        . '<body><main class="error-page"><p class="error-code">500</p><h1>服务器开小差了</h1>'
        . '<p>服务暂时不可用，请稍后再试。</p></main></body></html>';
    exit;
}

$emitter = new ResponseEmitter();
$emitter->emit($response);
