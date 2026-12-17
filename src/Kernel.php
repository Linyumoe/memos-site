<?php

declare(strict_types=1);

namespace App;

use App\Http\InstallHandler;
use App\Support\InstallationProbe;
use App\Support\SecurityHeaders;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\ResponseEmitter;
use Throwable;

/**
 * Shared HTTP kernel used by both root entry points:
 * - index.php (all normal requests)
 * - install.php (real file fallback that renders the installer without any
 *   rewrite rule; 404 once installed)
 */
final class Kernel
{
    public static function run(string $basePath, bool $installFileOnly = false): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        error_reporting(E_ALL);

        try {
            $request = ServerRequestFactory::createFromGlobals();
            $isHttps = $request->getUri()->getScheme() === 'https'
                || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off')
                || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

            $path = $request->getUri()->getPath();
            if ($path === '' || $path === null) {
                $path = '/';
            }

            // Fixed health marker for installer probe A (never depends on state).
            if ($request->getMethod() === 'GET' && $path === InstallationProbe::PATH_HEALTH) {
                $response = (new ResponseFactory())->createResponse(200)
                    ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                    ->withHeader('Cache-Control', 'no-store');
                $response->getBody()->write(InstallationProbe::HEALTH_MARKER);
                $response = SecurityHeaders::apply($response, $isHttps);
                (new ResponseEmitter())->emit($response);
                return;
            }

            $state = Application::detectInstallation($basePath);
            if ($state['installed'] && $installFileOnly) {
                $response = (new ResponseFactory())->createResponse(404)
                    ->withHeader('Content-Type', 'text/html; charset=utf-8');
                $response->getBody()->write(
                    '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
                    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                    . '<title>404 · 页面不存在</title><link rel="stylesheet" href="/assets/app.css"></head>'
                    . '<body><main class="error-page"><p class="error-code">404</p><h1>页面不存在</h1>'
                    . '<p>你访问的页面不存在或已被移动。</p></main></body></html>'
                );
                $response = SecurityHeaders::apply($response, $isHttps);
                (new ResponseEmitter())->emit($response);
                return;
            }

            if (!$state['installed']) {
                $handler = new InstallHandler($basePath);
                $response = $handler->handle($request, $state['config']);
            } else {
                [$app, $config] = Application::boot($basePath, $state['config']);
                if ($config->isProduction() && str_starts_with($config->appUrl(), 'https://') && !$isHttps) {
                    $target = $config->appUrl() . $path;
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

        (new ResponseEmitter())->emit($response);
    }
}
