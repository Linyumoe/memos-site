<?php

declare(strict_types=1);

namespace App\View;

use Twig\Environment;
use Throwable;

final class ErrorPage
{
    public static function title(int $status): string
    {
        return match ($status) {
            404 => '页面不存在',
            403 => '无权访问',
            400 => '请求无效',
            405 => '请求方式不被允许',
            429 => '请求过于频繁',
            default => '服务器开小差了',
        };
    }

    public static function message(int $status): string
    {
        return match ($status) {
            404 => '你访问的页面不存在，或已被移除。',
            403 => '你没有权限访问这个页面。',
            400 => '请求格式不正确。',
            405 => '该地址不支持这种请求方式。',
            429 => '操作太频繁了，请稍后再试。',
            default => '服务暂时不可用，请稍后再试。',
        };
    }

    public static function render(Environment $twig, int $status): string
    {
        $title = self::title($status);
        $message = self::message($status);
        try {
            return $twig->render('errors/error.html.twig', [
                'status' => $status,
                'title' => $title,
                'message' => $message,
            ]);
        } catch (Throwable) {
            $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . $status . ' · ' . $safeTitle . '</title>'
                . '<link rel="stylesheet" href="/assets/app.css"></head><body>'
                . '<main class="error-page"><p class="error-code">' . $status . '</p>'
                . '<h1>' . $safeTitle . '</h1><p>' . $safeMessage . '</p>'
                . '<p><a class="btn btn-primary" href="/">回到首页</a></p></main></body></html>';
        }
    }
}
