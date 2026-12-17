<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ForcePasswordChangeMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const ALLOWED_PATHS = ['/account/password', '/logout'];

    public function __construct(private ResponseFactoryInterface $responseFactory)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute('current_user');
        if (is_array($user) && (int) ($user['must_change_password'] ?? 0) === 1) {
            $path = $request->getUri()->getPath();
            if (!in_array($path, self::ALLOWED_PATHS, true)) {
                return $this->responseFactory
                    ->createResponse(302)
                    ->withHeader('Location', '/account/password');
            }
        }
        return $handler->handle($request);
    }
}
