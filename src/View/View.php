<?php

declare(strict_types=1);

namespace App\View;

use App\Support\Config;
use App\Support\DateGroup;
use App\Support\Settings;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

final class View
{
    public function __construct(
        private Environment $twig,
        private Settings $settings,
        private Config $config
    ) {
    }

    public function render(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $template,
        array $data = []
    ): ResponseInterface {
        $user = $request->getAttribute('current_user');
        $flash = $request->getAttribute('flash');
        $csrf = (string) ($request->getAttribute('csrf_token') ?? '');

        $path = $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();
        $globals = [
            'settings' => $this->settings->all(),
            'current_user' => is_array($user) ? $user : null,
            'flash' => is_array($flash) ? $flash : null,
            'csrf_token' => $csrf,
            'app_url' => $this->config->appUrl(),
            'timezone' => (string) ($request->getAttribute('timezone') ?? DateGroup::DEFAULT_TIMEZONE),
            'current_path' => $path,
            'current_url' => $path . ($query !== '' ? '?' . $query : ''),
            'search_query' => $path === '/search' ? (string) ($request->getQueryParams()['q'] ?? '') : '',
        ];

        $html = $this->twig->render($template, array_merge($globals, $data));
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function twig(): Environment
    {
        return $this->twig;
    }
}
