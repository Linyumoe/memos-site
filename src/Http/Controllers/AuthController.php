<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Service\AuthService;
use App\Support\Config;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AuthController extends BaseController
{
    public function __construct(
        View $view,
        Config $config,
        Settings $settings,
        AuthService $auth,
        private \App\Support\RateLimiter $rateLimiter
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function showRegister(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->auth->usersCount() === 0) {
            return $this->view->render($request, $response, 'auth/register.html.twig', [
                'setup_mode' => true,
                'setup_token_configured' => $this->auth->setupTokenConfigured(),
                'registration_open' => true,
                'username' => '',
                'error' => null,
            ]);
        }
        return $this->view->render($request, $response, 'auth/register.html.twig', [
            'setup_mode' => false,
            'setup_token_configured' => false,
            'registration_open' => $this->auth->registrationOpen(),
            'username' => '',
            'error' => null,
        ]);
    }

    public function register(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $this->post($request);
        $username = trim((string) ($post['username'] ?? ''));
        $password = (string) ($post['password'] ?? '');
        $passwordConfirm = (string) ($post['password_confirm'] ?? '');

        if ($this->auth->usersCount() === 0) {
            $setupToken = (string) ($post['setup_token'] ?? '');
            $result = $this->auth->setup($username, $password, $passwordConfirm, $setupToken);
            if ($result['ok']) {
                $response = $this->withSession($response, $result);
                $response = \App\Support\Flash::attach($response, 'success', '站点初始化完成，已创建站长账号', $this->config);
                return $this->redirect($response, '/');
            }
            $status = $result['status'] === 404 ? 404 : $result['status'];
            return $this->view->render(
                $request,
                $response->withStatus($status),
                'auth/register.html.twig',
                [
                    'setup_mode' => true,
                    'setup_token_configured' => $this->auth->setupTokenConfigured(),
                    'registration_open' => true,
                    'username' => $username,
                    'error' => $result['error'] ?? '初始化失败',
                ]
            );
        }

        if (!$this->auth->registrationOpen()) {
            return $this->view->render(
                $request,
                $response->withStatus(403),
                'auth/register.html.twig',
                [
                    'setup_mode' => false,
                    'setup_token_configured' => false,
                    'registration_open' => false,
                    'username' => $username,
                    'error' => '当前暂停注册',
                ]
            );
        }

        $limit = $this->rateLimiter->hit('register:' . $this->ip($request), 3, 3600);
        if (!$limit['allowed']) {
            $response = $response->withStatus(429)->withHeader('Retry-After', (string) $limit['retry_after']);
            return $this->view->render($request, $response, 'auth/register.html.twig', [
                'setup_mode' => false,
                'setup_token_configured' => false,
                'registration_open' => true,
                'username' => $username,
                'error' => '注册过于频繁，请稍后再试',
            ]);
        }

        $result = $this->auth->register($username, $password, $passwordConfirm);
        if ($result['ok']) {
            $response = $this->withSession($response, $result);
            $response = \App\Support\Flash::attach($response, 'success', '注册成功，欢迎加入', $this->config);
            return $this->redirect($response, '/');
        }
        return $this->view->render(
            $request,
            $response->withStatus($result['status']),
            'auth/register.html.twig',
            [
                'setup_mode' => false,
                'setup_token_configured' => false,
                'registration_open' => true,
                'username' => $username,
                'error' => $result['error'] ?? '注册失败',
            ]
        );
    }

    public function showLogin(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->user($request) !== null) {
            return $this->redirect($response, '/');
        }
        $query = $request->getQueryParams();
        return $this->view->render($request, $response, 'auth/login.html.twig', [
            'username' => '',
            'next' => $this->safeNext($query['next'] ?? null),
            'error' => null,
        ]);
    }

    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $post = $this->post($request);
        $username = trim((string) ($post['username'] ?? ''));
        $password = (string) ($post['password'] ?? '');
        $next = $this->safeNext($post['next'] ?? null);

        $result = $this->auth->login($username, $password, $this->ip($request));
        if ($result['ok']) {
            $response = $this->withSession($response, $result);
            if (!empty($result['must_change'])) {
                $response = \App\Support\Flash::attach($response, 'info', '请先修改初始密码', $this->config);
                return $this->redirect($response, '/account/password');
            }
            return $this->redirect($response, $next);
        }

        $status = (int) $result['status'];
        $response = $response->withStatus($status);
        if (isset($result['retry_after'])) {
            $response = $response->withHeader('Retry-After', (string) $result['retry_after']);
        }
        return $this->view->render($request, $response, 'auth/login.html.twig', [
            'username' => $username,
            'next' => $next,
            'error' => $result['error'] ?? '登录失败',
        ]);
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $token = $request->getAttribute('session_token');
        $this->auth->logout(is_string($token) ? $token : null);
        $response = $this->clearSession($response);
        $response = \App\Support\Flash::attach($response, 'info', '已退出登录', $this->config);
        return $this->redirect($response, '/');
    }
}
