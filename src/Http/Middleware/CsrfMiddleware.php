<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Config;
use App\Support\Cookies;
use App\Support\Csrf;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

final class CsrfMiddleware implements MiddlewareInterface
{
    private const UNSAFE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private Config $config)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookies = $request->getCookieParams();
        $existing = $cookies[Cookies::CSRF] ?? null;
        $token = is_string($existing) && Csrf::isValid($existing, $this->config)
            ? $existing
            : Csrf::generate($this->config);
        $needsCookie = $token !== $existing;

        $method = strtoupper($request->getMethod());
        // Once installed, /install always returns 404 (no state change), so it
        // does not need a CSRF token; the 404 route handles GET and POST alike.
        $path = rtrim($request->getUri()->getPath(), '/');
        if ($path !== '/install' && in_array($method, self::UNSAFE_METHODS, true)) {
            $post = $request->getParsedBody();
            if (!is_array($post)) {
                $post = $_POST;
            }
            if (!Csrf::verify($request, $post, $this->config)) {
                throw new HttpForbiddenException($request, '请求校验失败，请刷新页面后重试。');
            }
        }

        $request = $request->withAttribute('csrf_token', $token);
        $response = $handler->handle($request);
        if ($needsCookie) {
            $response = Cookies::set(
                $response,
                Cookies::CSRF,
                $token,
                time() + 31536000,
                $this->config,
                true
            );
        }
        return $response;
    }
}
