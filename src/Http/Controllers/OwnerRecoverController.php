<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Service\AuthService;
use App\Support\Config;
use App\Support\Flash;
use App\Support\RateLimiter;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Owner-only password recovery guarded by data/config.php recovery_token
 * (empty by default = disabled) and rate limited per IP.
 */
final class OwnerRecoverController extends BaseController
{
    public function __construct(
        View $view,
        Config $config,
        Settings $settings,
        AuthService $auth,
        private RateLimiter $rateLimiter
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function form(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'owner/recover.html.twig', [
            'enabled' => $this->auth->recoveryEnabled(),
            'error' => null,
        ]);
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $limit = $this->rateLimiter->hit('recover:' . $this->ip($request), 5, 3600);
        if (!$limit['allowed']) {
            $response = $response->withStatus(429)->withHeader('Retry-After', (string) $limit['retry_after']);
            return $this->view->render($request, $response, 'owner/recover.html.twig', [
                'enabled' => $this->auth->recoveryEnabled(),
                'error' => '尝试过于频繁，请稍后再试',
            ]);
        }

        $post = $this->post($request);
        $result = $this->auth->recoverOwner(
            (string) ($post['recovery_token'] ?? ''),
            (string) ($post['new_password'] ?? ''),
            (string) ($post['new_password_confirm'] ?? '')
        );
        if (!$result['ok']) {
            return $this->view->render($request, $response->withStatus(422), 'owner/recover.html.twig', [
                'enabled' => $this->auth->recoveryEnabled(),
                'error' => $result['error'] ?? '重置失败',
            ]);
        }

        $response = Flash::attach($response, 'success', '站长密码已重置，请使用新密码登录；建议随后清空 data/config.php 中的 recovery_token', $this->config);
        return $this->redirect($response, '/login');
    }
}
