<?php

declare(strict_types=1);

namespace App\Http;

use App\Service\InstallService;
use App\Support\Config;
use App\Support\Cookies;
use App\Support\EnvironmentCheck;
use App\Support\Flash;
use App\Support\InstallCsrf;
use App\Support\Password;
use App\Support\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Handles every request while the site is not installed:
 * - /install (GET form / POST submit) runs the web installation wizard;
 * - every other page request redirects to /install.
 */
final class InstallHandler
{
    private Environment $twig;

    public function __construct(private string $basePath)
    {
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
        $method = strtoupper($request->getMethod());

        if ($path !== '/install') {
            return $factory->createResponse(302)->withHeader('Location', '/install');
        }

        $isHttps = $this->isHttps($request);
        $cookies = $request->getCookieParams();
        $csrfToken = $cookies[Cookies::INSTALL_CSRF] ?? null;
        $needsCookie = !InstallCsrf::isValidToken($csrfToken);
        if ($needsCookie) {
            $csrfToken = InstallCsrf::generate();
        }
        $csrfToken = (string) $csrfToken;

        $defaults = [
            'site_url' => $existingConfig !== null ? $existingConfig->appUrl() : $this->prefillUrl($request, $isHttps),
            'username' => '',
            'display_name' => '',
        ];

        if ($method === 'GET') {
            $response = $this->render($factory->createResponse(200), $isHttps, $needsCookie, $csrfToken, $defaults, null);
            return $response;
        }
        if ($method !== 'POST') {
            return $this->render(
                $factory->createResponse(405),
                $isHttps,
                $needsCookie,
                $csrfToken,
                $defaults,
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

        if (!InstallCsrf::verify($request, $post)) {
            return $this->render(
                $factory->createResponse(403),
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                '请求校验失败，请刷新页面后重试。'
            );
        }

        $env = EnvironmentCheck::evaluate($this->basePath);
        if (!$env['ok']) {
            return $this->render(
                $factory->createResponse(422),
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                '环境检查未通过，请先解决以上问题后再提交。'
            );
        }

        [$siteUrl, $siteUrlError] = self::validateSiteUrl($values['site_url']);
        if ($siteUrlError !== null) {
            return $this->render($factory->createResponse(422), $isHttps, $needsCookie, $csrfToken, $values, $siteUrlError);
        }

        $usernameError = Validator::username($values['username']);
        if ($usernameError !== null) {
            return $this->render($factory->createResponse(422), $isHttps, $needsCookie, $csrfToken, $values, $usernameError);
        }

        $displayName = $values['display_name'] !== '' ? $values['display_name'] : $values['username'];
        $displayNameError = Validator::displayName($displayName);
        if ($displayNameError !== null) {
            return $this->render($factory->createResponse(422), $isHttps, $needsCookie, $csrfToken, $values, $displayNameError);
        }

        $password = (string) ($post['password'] ?? '');
        $passwordConfirm = (string) ($post['password_confirm'] ?? '');
        $passwordError = Password::validate($password);
        if ($passwordError !== null) {
            return $this->render($factory->createResponse(422), $isHttps, $needsCookie, $csrfToken, $values, $passwordError);
        }
        if (!hash_equals($password, $passwordConfirm)) {
            return $this->render($factory->createResponse(422), $isHttps, $needsCookie, $csrfToken, $values, '两次输入的密码不一致');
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
                $isHttps,
                $needsCookie,
                $csrfToken,
                $values,
                $result['error'] ?? '安装失败，请稍后重试'
            );
        }

        $config = $result['config'];
        $response = $factory->createResponse(302)->withHeader('Location', '/');
        if ($config instanceof Config) {
            $response = Cookies::set(
                $response,
                Cookies::SESSION,
                (string) $result['token'],
                (int) \App\Support\Clock::timestamp((string) $result['expires_at']),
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
     * @param array{site_url: string, username: string, display_name: string} $values
     */
    private function render(
        ResponseInterface $response,
        bool $isHttps,
        bool $needsCookie,
        string $csrfToken,
        array $values,
        ?string $error
    ): ResponseInterface {
        $env = EnvironmentCheck::evaluate($this->basePath);
        $html = $this->twig->render('install/index.html.twig', [
            'env' => $env,
            'csrf_token' => $csrfToken,
            'values' => $values,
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
