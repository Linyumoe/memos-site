<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\InstallService;
use App\Support\Clock;
use App\Support\Config;
use App\Support\Cookies;
use App\Support\EnvironmentCheck;
use App\Support\Flash;
use App\Support\InstallationProbe;
use App\Support\InstallCsrf;
use App\Support\Password;
use App\Support\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Handles every request while the site is not installed (SPEC v1.4):
 * - GET / (and any other path entering index.php) and /install.php render the
 *   installation wizard directly with HTTP 200 — no redirect, so the Nginx
 *   instructions are visible even without any rewrite rule;
 * - /install is an alias for the same page;
 * - /__health always returns the fixed text marker used by probe A.
 */
final class InstallHandler
{
    private Environment $twig;

    /**
     * @param array<string, mixed> $envOverrides test seam for simulated hosts
     * @param callable(string): (array{status: int, body: string}|null)|null $probeRunner test seam
     */
    public function __construct(
        private string $basePath,
        private array $envOverrides = [],
        private mixed $probeRunner = null
    ) {
        $loader = new FilesystemLoader($basePath . '/templates');
        $this->twig = new Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => false,
            'charset' => 'UTF-8',
            'cache' => false,
        ]);
    }

    public function handle(ServerRequestInterface $request, ?Config $existingConfig = null): ResponseInterface
    {
        $factory = new ResponseFactory();
        $path = $request->getUri()->getPath();
        if ($path === '') {
            $path = '/';
        }
        $method = strtoupper($request->getMethod());

        if ($path === InstallationProbe::PATH_HEALTH && $method === 'GET') {
            $response = $factory->createResponse(200)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
            $response->getBody()->write(InstallationProbe::HEALTH_MARKER);
            return $response;
        }

        $isHttps = $this->isHttps($request);
        $cookies = $request->getCookieParams();
        $csrfToken = $cookies[Cookies::INSTALL_CSRF] ?? null;
        $needsCookie = !InstallCsrf::isValidToken($csrfToken);
        if ($needsCookie) {
            $csrfToken = InstallCsrf::generate();
        }
        $csrfToken = (string) $csrfToken;

        $formAction = in_array($path, ['/', '/install', '/install/', '/install.php'], true) ? $path : '/';

        $defaults = [
            'site_url' => $existingConfig !== null ? $existingConfig->appUrl() : $this->prefillUrl($request, $isHttps),
            'username' => '',
            'display_name' => '',
        ];
        $confirmRoute = false;
        $confirmProtect = false;

        if ($method === 'GET') {
            return $this->render(
                $factory->createResponse(200),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $defaults,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                null
            );
        }
        if ($method !== 'POST') {
            return $this->render(
                $factory->createResponse(405),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $defaults,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                '安装向导仅支持 GET / POST 请求。'
            );
        }

        $post = $request->getParsedBody();
        if (!is_array($post)) {
            $post = $_POST;
        }
        $values = [
            'site_url' => trim((string) ($post['site_url'] ?? '')),
            'username' => trim((string) ($post['username'] ?? '')),
            'display_name' => trim((string) ($post['display_name'] ?? '')),
        ];
        $confirmRoute = (string) ($post['probe_confirm_route'] ?? '') === '1';
        $confirmProtect = (string) ($post['probe_confirm_protect'] ?? '') === '1';

        if (!InstallCsrf::verify($request, $post)) {
            return $this->render(
                $factory->createResponse(403),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                '请求校验失败，请刷新页面后重试。'
            );
        }

        $env = EnvironmentCheck::evaluate($this->basePath, $this->envOverrides);
        if (!$env['ok']) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                '环境检查未通过，请先解决以上问题后再提交。'
            );
        }

        $probe = $this->evaluateProbe($env, $request, $isHttps);
        $gateError = $this->gateError($probe, $confirmRoute, $confirmProtect);
        if ($gateError !== null) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $gateError,
                $env,
                $probe
            );
        }

        [$siteUrl, $siteUrlError] = self::validateSiteUrl($values['site_url']);
        if ($siteUrlError !== null) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $siteUrlError,
                $env,
                $probe
            );
        }

        $usernameError = Validator::username($values['username']);
        if ($usernameError !== null) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $usernameError,
                $env,
                $probe
            );
        }

        $displayName = $values['display_name'] !== '' ? $values['display_name'] : $values['username'];
        $displayNameError = Validator::displayName($displayName);
        if ($displayNameError !== null) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $displayNameError,
                $env,
                $probe
            );
        }

        $password = (string) ($post['password'] ?? '');
        $passwordConfirm = (string) ($post['password_confirm'] ?? '');
        $passwordError = Password::validate($password);
        if ($passwordError !== null) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $passwordError,
                $env,
                $probe
            );
        }
        if (!hash_equals($password, $passwordConfirm)) {
            return $this->render(
                $factory->createResponse(422),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                '两次输入的密码不一致',
                $env,
                $probe
            );
        }

        $result = (new InstallService($this->basePath))->install(
            (string) $siteUrl,
            $values['username'],
            $displayName,
            $password
        );

        if (!$result['ok']) {
            $status = (int) $result['status'];
            return $this->render(
                $factory->createResponse($status),
                $request,
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $formAction,
                $confirmRoute,
                $confirmProtect,
                $result['error'] ?? '安装失败，请稍后重试',
                $env,
                $probe
            );
        }

        $config = $result['config'];
        $response = $factory->createResponse(302)->withHeader('Location', '/');
        if ($config instanceof Config) {
            $response = Cookies::set(
                $response,
                Cookies::SESSION,
                (string) $result['token'],
                (int) Clock::timestamp((string) $result['expires_at']),
                $config,
                true
            );
            $response = Flash::attach($response, 'success', '站点安装完成，已自动登录站长账号', $config);
        }
        if ($needsCookie) {
            $response = Cookies::setRaw($response, Cookies::INSTALL_CSRF, $csrfToken, time() + 3600, $isHttps, true);
        }
        return $response;
    }

    /**
     * @param array<string, mixed> $env
     * @return array{required: bool, state: string, a: array{status: int|null, outcome: string, message: string}, b: array{status: int|null, outcome: string, message: string}, failed: list<string>, checked: bool, can_submit: bool}
     */
    private function evaluateProbe(array $env, ServerRequestInterface $request, bool $isHttps): array
    {
        $server = $env['server'];
        $software = strtolower((string) ($server['software'] ?? ''));
        if ($server['htaccess'] === true) {
            // Apache / LiteSpeed honour .htaccess: nothing to probe.
            $probe = InstallationProbe::skipped();
            $probe['required'] = false;
        } elseif (str_contains($software, 'development server') || PHP_SAPI === 'cli-server') {
            // PHP's single-process built-in server (local development / CI):
            // a self-request would deadlock until timeout, so probing is
            // skipped here; production hosts (Nginx, Caddy, ...) always probe.
            $probe = InstallationProbe::skipped();
            $probe['required'] = false;
        } else {
            $siteUrl = $this->prefillUrl($request, $isHttps);
            $runner = is_callable($this->probeRunner) ? $this->probeRunner : null;
            $probe = InstallationProbe::run($siteUrl, $runner);
            $probe['required'] = true;
        }
        $probe['can_submit'] = true;
        return $probe;
    }

    /**
     * @param array<string, mixed> $probe
     */
    private function gateError(array $probe, bool $confirmRoute, bool $confirmProtect): ?string
    {
        if (!($probe['required'] ?? false)) {
            return null;
        }
        if ($probe['state'] === InstallationProbe::STATE_RED) {
            $failed = (array) ($probe['failed'] ?? []);
            $detail = $failed !== [] ? implode('；', $failed) : 'Nginx 规则尚未生效';
            return '安全探测未通过：' . $detail . '。请先按页面提示配置 Nginx 规则并刷新确认后再提交。';
        }
        if ($probe['state'] === InstallationProbe::STATE_YELLOW && !($confirmRoute && $confirmProtect)) {
            return '无法自动探测 Nginx 规则是否生效：请先按页面提示确认规则已配置，并勾选两个确认项后再提交。';
        }
        return null;
    }

    /**
     * @param array{site_url: string, username: string, display_name: string} $values
     * @param array<string, mixed>|null $env
     * @param array<string, mixed>|null $probe
     */
    private function render(
        ResponseInterface $response,
        ServerRequestInterface $request,
        bool $isHttps,
        bool $needsCookie,
        string $csrfToken,
        array $values,
        string $formAction,
        bool $confirmRoute,
        bool $confirmProtect,
        ?string $error,
        ?array $env = null,
        ?array $probe = null
    ): ResponseInterface {
        $env = $env ?? EnvironmentCheck::evaluate($this->basePath, $this->envOverrides);
        $probe = $probe ?? $this->evaluateProbe($env, $request, $isHttps);

        $gateOk = true;
        if ($probe['required']) {
            if ($probe['state'] === InstallationProbe::STATE_RED) {
                $gateOk = false;
            } elseif ($probe['state'] === InstallationProbe::STATE_YELLOW) {
                $gateOk = $confirmRoute && $confirmProtect;
            }
        }
        $canSubmit = $env['ok'] && $gateOk;
        $probe['can_submit'] = $gateOk;

        $html = $this->twig->render('install/index.html.twig', [
            'env' => $env,
            'probe' => $probe,
            'confirm_route' => $confirmRoute,
            'confirm_protect' => $confirmProtect,
            'can_submit' => $canSubmit,
            'csrf_token' => $csrfToken,
            'values' => $values,
            'form_action' => $formAction,
            'error' => $error,
        ]);
        $response->getBody()->write($html);
        $response = $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        if ($needsCookie) {
            $response = Cookies::setRaw($response, Cookies::INSTALL_CSRF, $csrfToken, time() + 3600, $isHttps, true);
        }
        return $response;
    }

    /**
     * @return array{0: string|null, 1: string|null} [normalized url, error]
     */
    public static function validateSiteUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return [null, '请填写站点地址'];
        }
        if (strlen($url) > 255) {
            return [null, '站点地址过长'];
        }
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return [null, '站点地址不能包含空格或控制字符'];
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return [null, '站点地址格式不正确，请填写完整的 http(s):// 地址'];
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return [null, '站点地址必须以 http:// 或 https:// 开头'];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return [null, '站点地址不能包含用户名或密码'];
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return [null, '站点地址不能包含查询参数或 # 片段'];
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return [null, '站点地址请不要包含路径（部署在域名根目录）'];
        }
        $host = (string) $parts['host'];
        $hostPattern = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*|\[[0-9A-Fa-f:]+\])$/';
        if (!preg_match($hostPattern, $host)) {
            return [null, '站点地址中的域名格式不正确'];
        }
        $port = '';
        if (isset($parts['port'])) {
            $portNumber = (int) $parts['port'];
            if ($portNumber < 1 || $portNumber > 65535) {
                return [null, '站点地址中的端口不正确'];
            }
            $port = ':' . $portNumber;
        }
        return [$scheme . '://' . strtolower($host) . $port, null];
    }

    private function prefillUrl(ServerRequestInterface $request, bool $isHttps): string
    {
        $origin = InstallCsrf::originOf($request);
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== null) {
            return $origin;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        return ($isHttps ? 'https' : 'http') . '://' . $host;
    }

    private function isHttps(ServerRequestInterface $request): bool
    {
        return $request->getUri()->getScheme() === 'https'
            || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }
}
