<?php

declare(strict_types=1);

use App\Kernel;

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

$basePath = __DIR__;
require $basePath . '/vendor/autoload.php';
Kernel::run($basePath);
