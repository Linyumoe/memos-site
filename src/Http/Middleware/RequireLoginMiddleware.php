<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RequireLoginMiddleware implements MiddlewareInterface
{
    public function __construct(private ResponseFactoryInterface $responseFactory)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute('current_user');
        if (!is_array($user)) {
            $location = '/login';
            if (strtoupper($request->getMethod()) === 'GET') {
                $path = $request->getUri()->getPath();
                if ($path !== '' && $path !== '/') {
                    $location .= '?next=' . rawurlencode($path);
                }
            }
            return $this->responseFactory->createResponse(302)->withHeader('Location', $location);
        }
        return $handler->handle($request);
    }
}
