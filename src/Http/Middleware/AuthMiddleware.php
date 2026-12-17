<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Service\AuthService;
use App\Support\ClientIp;
use App\Support\Config;
use App\Support\Cookies;
use App\Support\DateGroup;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private AuthService $auth, private Config $config)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookies = $request->getCookieParams();
        $token = $cookies[Cookies::SESSION] ?? null;
        $user = null;
        $invalidSessionCookie = false;
        if (is_string($token) && $token !== '') {
            $user = $this->auth->userFromToken($token);
            if ($user === null) {
                $invalidSessionCookie = true;
            }
        }

        $request = $request
            ->withAttribute('current_user', $user)
            ->withAttribute('session_token', $user !== null && is_string($token) ? $token : null)
            ->withAttribute('client_ip', ClientIp::resolve($request, $this->config->trustedProxy()))
            ->withAttribute('timezone', DateGroup::resolveTimezone(
                isset($cookies[Cookies::TZ]) && is_string($cookies[Cookies::TZ]) ? $cookies[Cookies::TZ] : null
            ));

        $response = $handler->handle($request);
        if ($invalidSessionCookie) {
            $response = Cookies::clear($response, Cookies::SESSION, $this->config);
        }
        return $response;
    }
}
