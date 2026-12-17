<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Config;
use App\Support\Cookies;
use App\Support\Csrf;
use App\Support\Flash;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class FlashMiddleware implements MiddlewareInterface
{
    public function __construct(private Config $config)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookies = $request->getCookieParams();
        $hadCookie = isset($cookies[Cookies::FLASH]);
        $flash = Flash::read($request, $this->config);
        $request = $request->withAttribute('flash', $flash);
        $response = $handler->handle($request);
        if ($hadCookie) {
            $response = Cookies::clear($response, Cookies::FLASH, $this->config);
        }
        return $response;
    }
}
