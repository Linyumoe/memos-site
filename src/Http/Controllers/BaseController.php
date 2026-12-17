<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Service\AuthService;
use App\Support\Clock;
use App\Support\Config;
use App\Support\Cookies;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class BaseController
{
    public function __construct(
        protected View $view,
        protected Config $config,
        protected Settings $settings,
        protected AuthService $auth
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function user(ServerRequestInterface $request): ?array
    {
        $user = $request->getAttribute('current_user');
        return is_array($user) ? $user : null;
    }

    protected function userId(ServerRequestInterface $request): ?int
    {
        $user = $this->user($request);
        return $user === null ? null : (int) $user['id'];
    }

    protected function ip(ServerRequestInterface $request): string
    {
        return (string) ($request->getAttribute('client_ip') ?? '0.0.0.0');
    }

    /**
     * @return array<string, mixed>
     */
    protected function post(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        return is_array($parsed) ? $parsed : [];
    }

    protected function redirect(ResponseInterface $response, string $path, int $status = 302): ResponseInterface
    {
        return $response->withStatus($status)->withHeader('Location', $path);
    }

    /**
     * @param array{token: string, expires_at: string} $session
     */
    protected function withSession(ResponseInterface $response, array $session): ResponseInterface
    {
        return Cookies::set(
            $response,
            Cookies::SESSION,
            $session['token'],
            Clock::timestamp($session['expires_at']),
            $this->config,
            true
        );
    }

    protected function clearSession(ResponseInterface $response): ResponseInterface
    {
        return Cookies::clear($response, Cookies::SESSION, $this->config);
    }

    protected function safeNext(mixed $next, string $default = '/'): string
    {
        if (!is_string($next) || $next === '' || $next[0] !== '/' || str_starts_with($next, '//')) {
            return $default;
        }
        if (str_contains($next, '\\') || str_contains($next, "\r") || str_contains($next, "\n")) {
            return $default;
        }
        $parts = parse_url($next);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
            return $default;
        }
        return $next;
    }

    /**
     * @param callable(int): string $urlBuilder
     * @return array<string, mixed>
     */
    protected function pagination(int $page, int $perPage, int $total, callable $urlBuilder): array
    {
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $numbers = [];
        $start = max(1, $page - 2);
        $end = min($pages, $page + 2);
        for ($i = $start; $i <= $end; $i++) {
            $numbers[] = ['page' => $i, 'url' => $urlBuilder($i), 'current' => $i === $page];
        }
        return [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'prev' => $page > 1 ? $urlBuilder($page - 1) : null,
            'next' => $page < $pages ? $urlBuilder($page + 1) : null,
            'numbers' => $numbers,
        ];
    }
}
