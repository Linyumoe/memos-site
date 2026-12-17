<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Service\AuthService;
use App\Support\Config;
use App\Support\Flash;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AccountController extends BaseController
{
    public function __construct(View $view, Config $config, Settings $settings, AuthService $auth)
    {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        return $this->view->render($request, $response, 'account/index.html.twig', [
            'display_name' => (string) $user['display_name'],
            'error' => null,
        ]);
    }

    public function updateProfile(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $post = $this->post($request);
        $displayName = trim((string) ($post['display_name'] ?? ''));
        $result = $this->auth->updateDisplayName((int) $user['id'], $displayName);
        if (!$result['ok']) {
            return $this->view->render($request, $response->withStatus(422), 'account/index.html.twig', [
                'display_name' => $displayName,
                'error' => $result['error'] ?? '保存失败',
            ]);
        }
        $response = Flash::attach($response, 'success', '资料已保存', $this->config);
        return $this->redirect($response, '/account');
    }

    public function passwordForm(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        return $this->view->render($request, $response, 'account/password.html.twig', [
            'forced' => (int) $user['must_change_password'] === 1,
            'error' => null,
        ]);
    }

    public function changePassword(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $post = $this->post($request);
        $result = $this->auth->changePassword(
            (int) $user['id'],
            (string) ($post['current_password'] ?? ''),
            (string) ($post['new_password'] ?? ''),
            (string) ($post['new_password_confirm'] ?? '')
        );
        if (!$result['ok']) {
            return $this->view->render($request, $response->withStatus((int) $result['status']), 'account/password.html.twig', [
                'forced' => (int) $user['must_change_password'] === 1,
                'error' => $result['error'] ?? '修改失败',
            ]);
        }
        $response = $this->withSession($response, $result);
        $response = Flash::attach($response, 'success', '密码已更新，其他设备已退出登录', $this->config);
        return $this->redirect($response, '/');
    }
}
