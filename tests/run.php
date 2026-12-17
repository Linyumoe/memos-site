<?php

declare(strict_types=1);

require __DIR__ . '/HttpClient.php';

use App\Http\InstallHandler;
use App\Support\EnvironmentCheck;
use App\Support\InstallationProbe;

$basePath = dirname(__DIR__);
$baseUrl = rtrim((string) (getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080'), '/');
$appUrl = $baseUrl;
require $basePath . '/vendor/autoload.php';

// Warm up the server. Before installation every page redirects to /install and
// nothing is written to data/, so the test can verify a fresh deployment.
$warm = false;
for ($attempt = 0; $attempt < 40; $attempt++) {
    $ctx = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]);
    $warm = @file_get_contents($baseUrl . '/', false, $ctx);
    if ($warm !== false) {
        break;
    }
    usleep(250000);
}
if ($warm === false) {
    fwrite(STDERR, "Server not reachable at {$baseUrl}\n");
    exit(2);
}
if (is_file($basePath . '/data/config.php') || is_file($basePath . '/data/app.sqlite')) {
    fwrite(STDERR, "Acceptance tests require an uninstalled site (remove the data/ directory first).\n");
    exit(2);
}

$totalChecks = 0;
$failures = [];

function check(string $name, bool $condition, string $detail = ''): void
{
    global $totalChecks, $failures;
    $totalChecks++;
    if ($condition) {
        echo "  [PASS] {$name}\n";
    } else {
        echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $failures[] = $name . ($detail !== '' ? ": {$detail}" : '');
    }
}

function checkStatus(string $name, TestResponse $response, int $expected): void
{
    $detail = "expected HTTP {$expected}, got {$response->status}";
    if ($response->location() !== null) {
        $detail .= ", Location: {$response->location()}";
    }
    check($name, $response->status === $expected, $detail);
}

function checkContains(string $name, TestResponse|string $response, string $needle): void
{
    $body = $response instanceof TestResponse ? $response->body : $response;
    check($name, str_contains($body, $needle), "missing needle: {$needle}");
}

function checkNotContains(string $name, TestResponse|string $response, string $needle): void
{
    $body = $response instanceof TestResponse ? $response->body : $response;
    check($name, !str_contains($body, $needle), "unexpected needle present: {$needle}");
}

function checkStrContains(string $name, string $haystack, string $needle): void
{
    check($name, str_contains($haystack, $needle), 'missing needle: ' . $needle);
}

function checkStrNotContains(string $name, string $haystack, string $needle): void
{
    check($name, !str_contains($haystack, $needle), 'unexpected needle present: ' . $needle);
}

function csrfFrom(TestResponse $response): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $response->body, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    throw new RuntimeException('CSRF token not found in response');
}

function memoIdFromRedirect(TestResponse $response): int
{
    $location = (string) $response->location();
    if (!preg_match('#^/m/(\d+)$#', $location, $m)) {
        throw new RuntimeException('Unexpected memo redirect: ' . $location);
    }
    return (int) $m[1];
}

function dbRow(PDO $pdo, string $sql, array $params = []): ?array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function dbExec(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * @return array{json: array<string, mixed>|null, code: int}
 */
function runAdminHelper(string $action, string $username): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/helpers/admin_action.php')
        . ' ' . escapeshellarg($action) . ' ' . escapeshellarg($username) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    $json = json_decode(trim(implode("\n", $output)), true);
    return ['json' => is_array($json) ? $json : null, 'code' => $code, 'raw' => implode("\n", $output)];
}

function sessionTokenFromJar(string $jarFile): ?string
{
    $lines = file($jarFile, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lines as $line) {
        $clean = ltrim($line, '#');
        $parts = explode("\t", $clean);
        if (count($parts) >= 7 && $parts[5] === 'memos_session') {
            return $parts[6];
        }
    }
    return null;
}

function cardHtml(string $html, int $id): string
{
    if (preg_match('/<article class="memo-card" id="memo-' . $id . '".*?<\/article>/s', $html, $m)) {
        return $m[0];
    }
    return '';
}

function opsHtml(string $cardHtml): string
{
    if (preg_match('/<div class="memo-ops"[^>]*>(.*?)<\/div>\s*<\/header>/s', $cardHtml, $m)) {
        return $m[1];
    }
    return '';
}

function appBarHtml(string $html): string
{
    if (preg_match('/<header class="app-bar.*?<\/header>/s', $html, $m)) {
        return $m[0];
    }
    return '';
}

function footerHtml(string $html): string
{
    if (preg_match('/<footer class="site-footer".*?<\/footer>/s', $html, $m)) {
        return $m[0];
    }
    return '';
}

function createMemo(TestHttpClient $client, string $content, string $visibility = 'public', ?string $csrf = null): TestResponse
{
    if ($csrf === null) {
        $form = $client->get('/memos/new');
        $csrf = csrfFrom($form);
    }
    return $client->post('/memos', [
        '_csrf' => $csrf,
        'content' => $content,
        'visibility' => $visibility,
    ]);
}

// ---------------------------------------------------------------------------
echo "\n== A. 网页安装向导、环境自检与数据目录保护 ==\n";
$visitor = new TestHttpClient($baseUrl);

// Uninstalled state: / and /install.php render the installer directly (200),
// /install is an alias, /__health returns the fixed marker and static assets load.
$homePre = $visitor->get('/');
checkStatus('未安装时首页直接渲染安装向导（200，不重定向）', $homePre, 200);
checkContains('未安装时首页即安装页', $homePre, '站点安装向导');
check('未安装时首页不重定向到 /install', $homePre->location() === null, (string) $homePre->location());
$loginPre = $visitor->get('/login');
checkStatus('未安装时访问登录页也直接渲染安装向导（200）', $loginPre, 200);
checkContains('未安装时登录页请求渲染安装页', $loginPre, '站点安装向导');
$regPre = $visitor->get('/register');
checkStatus('未安装时访问注册页也直接渲染安装向导（200）', $regPre, 200);
$unknownPre = $visitor->get('/some/unknown-page');
checkStatus('未安装时未知路径也直接渲染安装向导（200）', $unknownPre, 200);
$postPre = $visitor->post('/login', ['username' => 'x', 'password' => 'y']);
check('未安装时 POST 不重定向、原地渲染安装页（缺 CSRF 为 403 校验页）', $postPre->status === 403 && $postPre->location() === null && str_contains($postPre->body, '站点安装向导'), 'status=' . $postPre->status);
$installPhpPre = $visitor->get('/install.php');
checkStatus('未安装时真实文件 /install.php 可直接打开安装页（200）', $installPhpPre, 200);
checkContains('/install.php 渲染同一安装页面', $installPhpPre, '站点安装向导');
$healthPre = $visitor->get('/__health');
checkStatus('未安装时 /__health 返回 200', $healthPre, 200);
check('未安装时 /__health 返回固定标记', $healthPre->body === 'memos-health-ok', $healthPre->body);
$asset = $visitor->get('/assets/app.css');
checkStatus('静态资源 /assets/app.css 正常加载（200）', $asset, 200);
check('静态 CSS 内容类型正确', str_contains((string) $asset->header('content-type'), 'text/css'), (string) $asset->header('content-type'));

// Environment self-check (simulated environments, independent from the test host).
$envOk = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80200, 'php_version' => '8.2.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl', 'gd'], 'gd_webp' => true, 'imagick' => false, 'data_writable' => true, 'server_software' => 'Apache/2.4']);
check('环境自检：依赖齐全时通过', $envOk['ok'] === true && $envOk['blocking'] === []);
check('环境自检：Apache 识别为读取 .htaccess', $envOk['server']['htaccess'] === true);
$envPhp = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80100, 'php_version' => '8.1.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl'], 'gd_webp' => true, 'data_writable' => true, 'server_software' => 'Apache']);
check('环境自检：PHP < 8.2 阻止安装', $envPhp['ok'] === false && count($envPhp['blocking']) >= 1);
$envExt = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80300, 'php_version' => '8.3.0', 'extensions' => ['mbstring', 'fileinfo', 'openssl'], 'gd_webp' => true, 'data_writable' => true, 'server_software' => 'Apache']);
check('环境自检：缺少必需扩展阻止安装', $envExt['ok'] === false && str_contains(implode(' ', $envExt['blocking']), 'pdo_sqlite'));
$envNoFinfo = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80300, 'php_version' => '8.3.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'openssl'], 'gd_webp' => true, 'data_writable' => true, 'server_software' => 'Apache']);
$finfoDetails = implode(' ', array_map(static fn ($c) => (string) ($c['detail'] ?? ''), $envNoFinfo['checks']));
check('环境自检：缺少 fileinfo 不阻止安装（仅提示回退 getimagesize）', $envNoFinfo['ok'] === true && str_contains($finfoDetails, 'getimagesize'));
$envWrite = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80300, 'php_version' => '8.3.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl'], 'gd_webp' => true, 'data_writable' => false, 'server_software' => 'Apache']);
check('环境自检：data/ 不可写阻止安装', $envWrite['ok'] === false && str_contains(implode(' ', $envWrite['blocking']), 'data/ 目录不可写'));
$envNoGd = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80300, 'php_version' => '8.3.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl'], 'gd_webp' => false, 'imagick' => false, 'data_writable' => true, 'server_software' => 'Apache']);
check('环境自检：缺少 GD/Imagick 仅提示不阻止', $envNoGd['ok'] === true && $envNoGd['warnings'] !== []);
$envNginx = EnvironmentCheck::evaluate($basePath, ['php_version_id' => 80300, 'php_version' => '8.3.0', 'extensions' => ['pdo_sqlite', 'mbstring', 'fileinfo', 'openssl'], 'gd_webp' => true, 'data_writable' => true, 'server_software' => 'nginx/1.24']);
check('环境自检：Nginx 识别为不读 .htaccess 并给出警告', $envNginx['server']['htaccess'] === false && $envNginx['server']['nginx'] === true && str_contains(implode(' ', $envNginx['warnings']), '不读取 .htaccess'));
check('Nginx 规则片段（v1.4）：含 try_files、目录拒绝、点文件、敏感后缀与 composer.* 且不再使用 deny all',
    str_contains($envNginx['server']['nginx_snippet'], 'try_files $uri $uri/ /index.php?$query_string')
    && str_contains($envNginx['server']['nginx_snippet'], 'location ~ ^/(?:data|src|templates|vendor|tests|\.git|\.github)(?:/|$)')
    && str_contains($envNginx['server']['nginx_snippet'], 'location ~ /\\.(?!well-known/)')
    && str_contains($envNginx['server']['nginx_snippet'], 'sqlite|sqlite3|db|twig|md|lock|log|zip')
    && str_contains($envNginx['server']['nginx_snippet'], 'composer\\.json|composer\\.lock')
    && !str_contains($envNginx['server']['nginx_snippet'], 'deny all'));

// Double probe logic (SPEC v1.4) through the fixed-path test seam.
$probeFetch = static function (array $responses): callable {
    return static function (string $url) use ($responses) {
        foreach ($responses as $suffix => $result) {
            if (str_ends_with($url, $suffix)) {
                return $result;
            }
        }
        return null;
    };
};
$probeGreen = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => ['status' => 200, 'body' => 'memos-health-ok'],
    '/templates/home.html.twig' => ['status' => 404, 'body' => 'not found'],
]));
check('双探测：路由 200 含标记 + 模板 404 → 绿色通过', $probeGreen['state'] === InstallationProbe::STATE_GREEN && $probeGreen['failed'] === []);
$probeRedA = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => ['status' => 404, 'body' => 'not found'],
    '/templates/home.html.twig' => ['status' => 404, 'body' => 'not found'],
]));
check('双探测：仅配拒绝规则未配 try_files（A=404）→ 红色', $probeRedA['state'] === InstallationProbe::STATE_RED && str_contains(implode(' ', $probeRedA['failed']), '页面路由未生效'));
$probeRedB = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => ['status' => 200, 'body' => 'memos-health-ok'],
    '/templates/home.html.twig' => ['status' => 200, 'body' => '{{ template }}'],
]));
check('双探测：只配 try_files 未配拒绝规则（B=200）→ 红色', $probeRedB['state'] === InstallationProbe::STATE_RED && str_contains(implode(' ', $probeRedB['failed']), '目录保护规则尚未生效'));
$probeGreen403 = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => ['status' => 200, 'body' => 'memos-health-ok'],
    '/templates/home.html.twig' => ['status' => 403, 'body' => 'forbidden'],
]));
check('双探测：目录保护返回 403 也通过', $probeGreen403['state'] === InstallationProbe::STATE_GREEN);
$probeYellow = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => null,
    '/templates/home.html.twig' => null,
]));
check('双探测：主机禁外连无法探测 → 黄色警告', $probeYellow['state'] === InstallationProbe::STATE_YELLOW);
$probeMark = InstallationProbe::run('http://example.test', $probeFetch([
    '/__health' => ['status' => 200, 'body' => 'something-else'],
    '/templates/home.html.twig' => ['status' => 404, 'body' => ''],
]));
check('双探测：/__health 未含固定标记 → 红色', $probeMark['state'] === InstallationProbe::STATE_RED);

// Simulated Nginx install pages (render with env/probe seams, no HTTP self-call).
$simulateInstallPage = static function (string $probeState, ?array $probeResult, array $extraPost = []) use ($basePath, $baseUrl): string {
    $envOverrides = [
        'php_version_id' => 80236, 'php_version' => '8.2.36',
        'extensions' => ['pdo_sqlite', 'mbstring', 'openssl', 'gd', 'fileinfo'],
        'gd_webp' => true, 'imagick' => false, 'data_writable' => true,
        'server_software' => 'nginx/1.30.8',
    ];
    $runner = $probeResult === null ? null : static function (string $url) use ($probeResult) {
        return str_contains($url, '/__health') ? ($probeResult['a'] ?? null) : ($probeResult['b'] ?? null);
    };
    $handler = new InstallHandler($basePath, $envOverrides, $runner);
    $factory = new \Slim\Psr7\Factory\ServerRequestFactory();
    $request = $factory->createServerRequest('GET', $baseUrl . '/');
    return (string) $handler->handle($request, null)->getBody();
};
$nginxRedA = $simulateInstallPage('red', ['a' => ['status' => 404, 'body' => 'not found'], 'b' => ['status' => 404, 'body' => '']]);
checkStrContains('Nginx 安装页（红）：标题含当前服务器', $nginxRedA, '需要手动添加的 Nginx 规则（当前服务器：nginx/1.30.8）');
checkStrContains('Nginx 安装页（红）：明确写出 Nginx 不读取 .htaccess', $nginxRedA, '不会读取 <code>.htaccess</code>');
checkStrContains('Nginx 安装页（红）：给出 v1.4 完整规则（try_files）', $nginxRedA, 'try_files $uri $uri/ /index.php?$query_string');
checkStrContains('Nginx 安装页（红）：给出目录拒绝与后缀兜底', $nginxRedA, 'sqlite|sqlite3|db|twig|md|lock|log|zip');
checkStrContains('Nginx 安装页（红）：失败项说明路由未生效', $nginxRedA, '页面路由未生效');
checkStrContains('Nginx 安装页（红）：提交按钮被禁用', $nginxRedA, 'js-install-submit" disabled');
checkStrNotContains('Nginx 安装页不再使用旧版 deny all 片段', $nginxRedA, 'deny all');
checkStrContains('Nginx 安装页保留静态兜底提示行', $nginxRedA, '当前为 Nginx：路由与目录保护由面板中的 Nginx 规则提供');
$nginxRedB = $simulateInstallPage('red', ['a' => ['status' => 200, 'body' => 'memos-health-ok'], 'b' => ['status' => 200, 'body' => '{{ home }}']]);
checkStrContains('Nginx 安装页（红 B）：目录保护未生效提示', $nginxRedB, '目录保护规则尚未生效，安装后 data/app.sqlite 会被直接下载');
checkStrContains('Nginx 安装页（红 B）：提交按钮被禁用', $nginxRedB, 'js-install-submit" disabled');
$nginxGreen = $simulateInstallPage('green', ['a' => ['status' => 200, 'body' => 'memos-health-ok'], 'b' => ['status' => 404, 'body' => '']]);
checkStrContains('Nginx 安装页（绿）：显示规则已生效', $nginxGreen, 'Nginx 规则已生效（路由 + 目录保护）');
checkStrContains('Nginx 安装页（绿）：规则折叠在「查看规则」里', $nginxGreen, '<summary>查看规则</summary>');
checkStrNotContains('Nginx 安装页（绿）：提交按钮可用', $nginxGreen, 'js-install-submit" disabled');
$nginxYellow = $simulateInstallPage('yellow', ['a' => null, 'b' => null]);
checkStrContains('Nginx 安装页（黄）：提示无法自动探测', $nginxYellow, '无法自动探测 Nginx 规则是否生效');
checkStrContains('Nginx 安装页（黄）：两个确认勾选框', $nginxYellow, 'name="probe_confirm_route"');
checkStrContains('Nginx 安装页（黄）：第二个确认勾选框', $nginxYellow, 'name="probe_confirm_protect"');
checkStrContains('Nginx 安装页（黄）：未勾选时禁用提交', $nginxYellow, 'js-install-submit" disabled');
checkStrContains('Nginx 安装页（黄）：仍展开完整规则', $nginxYellow, 'location ~ /\\.(?!well-known/)');
// POST while Nginx probe is red must be refused (422) and create nothing.
$handlerRed = new InstallHandler($basePath, [
    'php_version_id' => 80236, 'php_version' => '8.2.36',
    'extensions' => ['pdo_sqlite', 'mbstring', 'openssl', 'gd'], 'gd_webp' => true, 'imagick' => false,
    'data_writable' => true, 'server_software' => 'nginx/1.30.8',
], static fn (string $url) => str_contains($url, '/__health') ? ['status' => 404, 'body' => ''] : ['status' => 404, 'body' => '']);
$redPostReq = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', $baseUrl . '/install');
$redResp = $handlerRed->handle($redPostReq, null);
check('Nginx 探测红色时提交安装被拒绝（非 302 且不落盘）', $redResp->getStatusCode() !== 302 && !is_file($basePath . '/data/config.php'));

// Wizard page + CSRF cookie.
$installClient = new TestHttpClient($baseUrl);
$installPage = $installClient->get('/install');
checkStatus('安装向导页面可访问（200）', $installPage, 200);
checkContains('安装页标题', $installPage, '站点安装向导');
foreach (['site_url', 'username', 'display_name', 'password', 'password_confirm', '_csrf'] as $fieldName) {
    checkContains('安装页包含字段 ' . $fieldName, $installPage, 'name="' . $fieldName . '"');
}
checkContains('站点地址按当前访问地址预填', $installPage, 'value="' . $appUrl . '"');
checkContains('安装页展示环境自检', $installPage, '环境自检');
checkContains('安装页提示抢注风险与 data/ 重装方法', $installPage, '谁先完成安装，谁就是站长');
checkContains('安装页说明删除 data/ 可重新安装', $installPage, '删除整个');
check('安装页不包含明文 .env 配置要求', !str_contains($installPage->body, 'SETUP_TOKEN'));
checkContains('安装页表单带探测状态（PHP 内置开发服务器跳过自探测）', $installPage, 'data-probe-state="none"');
checkContains('安装页在环境通过时允许提交', $installPage, 'data-env-ok="1"');
checkNotContains('安装页提交按钮默认可用（非 disabled）', $installPage, 'js-install-submit" disabled');
check('安装页引用前端脚本处理勾选确认', str_contains($installPage->body, '/assets/app.js'));
$installCsrf = csrfFrom($installPage);
check('安装 CSRF Cookie 为 HttpOnly + SameSite=Lax', (bool) preg_grep('/install_csrf=.*HttpOnly.*SameSite=Lax/', $installPage->headers('set-cookie')));
$installCsp = (string) $installPage->header('content-security-policy');
check('安装页带 CSP 且 script-src 无 unsafe-inline', str_contains($installCsp, "script-src 'self'") && !str_contains($installCsp, "script-src 'self' 'unsafe-inline'") && str_contains($installCsp, "frame-ancestors 'none'"), $installCsp);
check('安装页带 nosniff / X-Frame-Options', $installPage->header('x-content-type-options') === 'nosniff' && $installPage->header('x-frame-options') === 'DENY');

// CSRF and validation failures must not write anything.
$validPost = [
    '_csrf' => $installCsrf,
    'site_url' => $appUrl,
    'username' => 'owner',
    'display_name' => '站长',
    'password' => 'OwnerPass123!',
    'password_confirm' => 'OwnerPass123!',
];
$r = $installClient->post('/install', ['site_url' => $appUrl, 'username' => 'owner', 'password' => 'OwnerPass123!', 'password_confirm' => 'OwnerPass123!']);
checkStatus('安装提交缺少 CSRF 被拒绝（403）', $r, 403);
check('缺少 CSRF 时未写入 config.php', !is_file($basePath . '/data/config.php'));
check('缺少 CSRF 时未创建数据库', !is_file($basePath . '/data/app.sqlite'));

$r = $installClient->post('/install', array_merge($validPost, ['site_url' => 'ftp://evil.example']));
checkStatus('非法站点地址被拒绝（422）', $r, 422);
checkContains('非法站点地址提示', $r, 'http:// 或 https://');
$r = $installClient->post('/install', array_merge($validPost, ['site_url' => $appUrl . '/subpath']));
checkStatus('带路径的站点地址被拒绝（422）', $r, 422);
$r = $installClient->post('/install', array_merge($validPost, ['username' => 'a']));
checkStatus('非法站长用户名被拒绝（422）', $r, 422);
$r = $installClient->post('/install', array_merge($validPost, ['password' => 'short', 'password_confirm' => 'short']));
checkStatus('安装时弱密码被拒绝（422）', $r, 422);
$r = $installClient->post('/install', array_merge($validPost, ['password_confirm' => 'OtherPass123!']));
checkStatus('两次密码不一致被拒绝（422）', $r, 422);
check('校验失败后未写入 config.php', !is_file($basePath . '/data/config.php'));
check('校验失败后未创建数据库', !is_file($basePath . '/data/app.sqlite'));
check('校验失败后未创建任何用户', !is_dir($basePath . '/data') || !is_file($basePath . '/data/app.sqlite'));

// Successful install.
$r = $installClient->post('/install', $validPost);
checkStatus('填写正确信息后安装成功并跳转（302）', $r, 302);
check('安装成功后跳转首页', $r->location() === '/');
$installCookie = (string) $r->header('set-cookie');
check('安装成功下发会话 Cookie（HttpOnly/SameSite=Lax）', str_contains($installCookie, 'memos_session=') && stripos($installCookie, 'HttpOnly') !== false && stripos($installCookie, 'SameSite=Lax') !== false, $installCookie);
$configFile = $basePath . '/data/config.php';
check('安装完成后生成 data/config.php', is_file($configFile));
check('安装完成后写入 data/.htaccess', is_file($basePath . '/data/.htaccess'));
$configRaw = (string) @file_get_contents($configFile);
check('config.php 写入的 app_url 与提交一致', str_contains($configRaw, $appUrl), $configRaw);
check('config.php 自动生成 64 位十六进制 session_secret', (bool) preg_match("/'session_secret'\s*=>\s*'([0-9a-f]{64})'/", $configRaw, $secretMatch));
check('config.php 默认 recovery_token 为空（禁用恢复页）', (bool) preg_match("/'recovery_token'\s*=>\s*''/", $configRaw));
check('config.php 默认 trusted_proxy 为空', (bool) preg_match("/'trusted_proxy'\s*=>\s*''/", $configRaw));
check('config.php 不包含明文密码', !str_contains($configRaw, 'OwnerPass123!'));
$configValues = require $configFile;
check('config.php 可直接被 PHP 读取为数组', is_array($configValues) && ($configValues['app_url'] ?? '') === $appUrl);

$dbPath = $basePath . '/data/app.sqlite';
check('安装完成后自动创建 SQLite 数据库', is_file($dbPath));
$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA busy_timeout = 5000');
$ownerRow = dbRow($pdo, 'SELECT * FROM users WHERE username = ?', ['owner']);
check('安装向导创建站长账号（role=owner）', is_array($ownerRow) && $ownerRow['role'] === 'owner');
check('安装向导写入站长显示名', is_array($ownerRow) && $ownerRow['display_name'] === '站长');
check('站长密码以哈希存储（非明文、非简单 md5）', is_array($ownerRow) && $ownerRow['password_hash'] !== 'OwnerPass123!' && preg_match('/^\$(argon2id|2y)\$/', (string) $ownerRow['password_hash']) === 1, (string) ($ownerRow['password_hash'] ?? ''));
check('数据库仅存在一名 owner', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn() === 1);
check('安装表单不含 role 字段（不能指定角色）', !str_contains($installPage->body, 'name="role"'));
check('安装后数据表全部初始化', (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('users', 'sessions', 'memos', 'settings', 'rate_limits', 'admin_logs', 'memo_images', 'titles', 'user_titles')")->fetchColumn() === 9);
$userColumns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
check('users 表预留 avatar_key / avatar_updated_at 列（v1.6）', in_array('avatar_key', $userColumns, true) && in_array('avatar_updated_at', $userColumns, true));
check('users 表预留 title_id 列（v1.10）', in_array('title_id', $userColumns, true));
$titleColumns = array_column($pdo->query('PRAGMA table_info(titles)')->fetchAll(), 'name');
check('titles 表含 name / color / created_at / updated_at', $titleColumns === ['id', 'name', 'color', 'created_at', 'updated_at'], implode(',', $titleColumns));
$userTitleColumns = array_column($pdo->query('PRAGMA table_info(user_titles)')->fetchAll(), 'name');
check('user_titles 表含 user_id / title_id / granted_at / granted_by', $userTitleColumns === ['user_id', 'title_id', 'granted_at', 'granted_by'], implode(',', $userTitleColumns));
check('titles.color 仅允许 9 个白名单值', str_contains((string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'titles'")->fetchColumn(), "'violet'"));
$titleFk = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
check('users.title_id 外键 ON DELETE SET NULL', str_contains((string) $titleFk, 'ON DELETE SET NULL'));

// Auto-login + site usable.
$owner = $installClient;
$ownerHome = $owner->get('/');
checkStatus('安装后自动登录并可访问首页（200）', $ownerHome, 200);
checkContains('首页显示站点名', $ownerHome, '碎片笔记');
checkContains('安装后首页显示站长标识', $ownerHome, '站长');
checkContains('安装成功 Flash 提示', $ownerHome, '站点安装完成');
checkNotContains('安装 Flash 只展示一次', $owner->get('/'), '站点安装完成');
checkContains('站长可在头像下拉菜单看到后台入口', $ownerHome, 'href="/admin"');
checkContains('登录后首页时间线顶部直接内嵌编辑器', $ownerHome, 'id="editor"');
checkContains('登录后首页时间线顶部为编辑态（editor-home）', $ownerHome, 'editor editor-home');
checkContains('登录后可见头像芯片菜单退出登录按钮', $ownerHome, '退出登录</span>');
checkContains('首页默认 robots noindex', $ownerHome, '<meta name="robots" content="noindex, nofollow">');
$ownerReg = $owner->get('/register');
checkStatus('安装后注册页为普通注册（200）', $ownerReg, 200);
checkStatus('已安装后 /install.php 返回 404', $visitor->get('/install.php'), 404);
checkStatus('已安装后 POST /install.php 返回 404', $visitor->post('/install.php', ['username' => 'x']), 404);
$healthInstalled = $visitor->get('/__health');
check('已安装后 /__health 仍返回固定标记', $healthInstalled->status === 200 && $healthInstalled->body === 'memos-health-ok', $healthInstalled->status . ' ' . $healthInstalled->body);

// Security headers on app responses.
$csp = (string) $ownerHome->header('content-security-policy');
check('CSP 默认 default-src self', str_contains($csp, "default-src 'self'"), $csp);
check('CSP script-src self 无 unsafe-inline', str_contains($csp, "script-src 'self'") && !str_contains($csp, "script-src 'self' 'unsafe-inline'"), $csp);
check('CSP style-src 允许 inline', str_contains($csp, "style-src 'self' 'unsafe-inline'"), $csp);
check('CSP frame-ancestors none', str_contains($csp, "frame-ancestors 'none'"), $csp);
check('CSP base-uri/form-action self', str_contains($csp, "base-uri 'self'") && str_contains($csp, "form-action 'self'"), $csp);
check('X-Content-Type-Options: nosniff', $ownerHome->header('x-content-type-options') === 'nosniff');
check('Referrer-Policy 正确', $ownerHome->header('referrer-policy') === 'strict-origin-when-cross-origin');
check('Cross-Origin-Resource-Policy: same-origin', $ownerHome->header('cross-origin-resource-policy') === 'same-origin');
check('X-Frame-Options: DENY', $ownerHome->header('x-frame-options') === 'DENY');
check('CSRF Cookie 为 HttpOnly + SameSite=Lax', (bool) preg_grep('/csrf_token=.*HttpOnly.*SameSite=Lax/', $ownerHome->headers('set-cookie')));

$notFoundPage = $visitor->get('/no-such-page');
checkStatus('未知路径返回 404', $notFoundPage, 404);
check('错误响应同样带有 CSP', str_contains((string) $notFoundPage->header('content-security-policy'), "default-src 'self'"));
check('错误响应同样带有 nosniff', $notFoundPage->header('x-content-type-options') === 'nosniff');
checkNotContains('错误页不泄露文件路径或堆栈', $notFoundPage, 'vendor/');
checkNotContains('错误页不暴露 PHP 堆栈', $notFoundPage, 'Stack trace');

// Install channel closes permanently after installation.
$r = $visitor->get('/install');
checkStatus('安装完成后 GET /install 返回 404', $r, 404);
$r = $visitor->post('/install', ['username' => 'attacker', 'password' => 'Attacker123!', 'password_confirm' => 'Attacker123!']);
checkStatus('安装完成后 POST /install 一律返回 404（无需 CSRF）', $r, 404);
check('安装完成后 POST /install 未创建新账号', (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1);

// Sensitive paths must not be downloadable (403/404; no content leak).
foreach (['/data/app.sqlite', '/data/config.php', '/data/.htaccess', '/src/Support/Config.php', '/templates/layout.html.twig', '/vendor/autoload.php', '/composer.json', '/README.md', '/SPEC.md', '/.htaccess'] as $sensitivePath) {
    $resp = $visitor->get($sensitivePath);
    check('直接访问 ' . $sensitivePath . ' 被拒绝（403/404）', in_array($resp->status, [403, 404], true), 'status=' . $resp->status);
    check('直接访问 ' . $sensitivePath . ' 不返回源码或数据', !str_contains($resp->body, 'SQLite format 3') && !str_contains($resp->body, 'session_secret') && !str_contains($resp->body, 'DB::connect'), 'status=' . $resp->status);
}
$dataDirResponse = $visitor->get('/data/');
check('直接访问 /data/ 目录被拒绝（403/404）', in_array($dataDirResponse->status, [403, 404], true), 'status=' . $dataDirResponse->status);

check('所有用户角色仅限 owner/user', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role NOT IN ('owner', 'user')")->fetchColumn() === 0);

// ---------------------------------------------------------------------------
echo "\n== B. 注册、角色与注册限流 ==\n";
$alice = new TestHttpClient($baseUrl);
$aliceReg = $alice->get('/register');
$aliceCsrf0 = csrfFrom($aliceReg);
$r = $alice->post('/register', ['_csrf' => $aliceCsrf0, 'username' => 'alice', 'password' => 'AlicePass123!', 'password_confirm' => 'AlicePass123!']);
checkStatus('第二个注册用户注册成功', $r, 302);
$aliceRow = dbRow($pdo, 'SELECT * FROM users WHERE username = ?', ['alice']);
check('第二个注册用户为 user 角色', is_array($aliceRow) && $aliceRow['role'] === 'user');

$bob = new TestHttpClient($baseUrl);
$bobReg = $bob->get('/register');
$r = $bob->post('/register', ['_csrf' => csrfFrom($bobReg), 'username' => 'bob', 'password' => 'BobPass123!', 'password_confirm' => 'BobPass123!']);
checkStatus('第三个用户注册成功', $r, 302);

$carol = new TestHttpClient($baseUrl);
$carolReg = $carol->get('/register');
$r = $carol->post('/register', ['_csrf' => csrfFrom($carolReg), 'username' => 'carol', 'password' => 'CarolPass123!', 'password_confirm' => 'CarolPass123!']);
checkStatus('第四个用户（第 3 次注册请求）注册成功', $r, 302);
$carolRow = dbRow($pdo, 'SELECT * FROM users WHERE username = ?', ['carol']);
check('第四个用户为 user 角色', is_array($carolRow) && $carolRow['role'] === 'user');

$dave = new TestHttpClient($baseUrl);
$daveReg = $dave->get('/register');
$r = $dave->post('/register', ['_csrf' => csrfFrom($daveReg), 'username' => 'dave', 'password' => 'DavePass123!', 'password_confirm' => 'DavePass123!']);
checkStatus('同一 IP 第 4 次注册被限流（429）', $r, 429);
check('注册限流返回 Retry-After', $r->header('retry-after') !== null);
checkContains('注册限流提示', $r, '注册过于频繁');
check('被限流的用户未被创建', dbRow($pdo, 'SELECT id FROM users WHERE username = ?', ['dave']) === null);

// ---------------------------------------------------------------------------
echo "\n== C. 登录、会话与拒绝错误口令 ==\n";
$loginBad = new TestHttpClient($baseUrl);
$loginPage = $loginBad->get('/login');
$r = $loginBad->post('/login', ['_csrf' => csrfFrom($loginPage), 'username' => 'alice', 'password' => 'WrongPassword1']);
checkStatus('错误密码登录返回 401', $r, 401);
checkContains('登录失败统一提示不泄露用户是否存在', $r, '用户名或密码错误');

$alice2 = new TestHttpClient($baseUrl);
$lp = $alice2->get('/login');
$r = $alice2->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'ALICE', 'password' => 'AlicePass123!']);
checkStatus('用户名不区分大小写可登录并跳转', $r, 302);
check('登录跳转首页', $r->location() === '/');
$alice2Home = $alice2->get('/');
checkContains('alice2 登录态首页显示内联编辑器', $alice2Home, 'class="editor editor-home');
checkContains('alice2 登录态头像下拉菜单含账户设置', $alice2Home, '账户设置</span>');
checkContains('alice2 登录态头像芯片带 aria-label', $alice2Home, 'aria-label="账户菜单：');

$aliceCsrf = csrfFrom($alice->get('/'));

// ---------------------------------------------------------------------------
echo "\n== D. 发布笔记与三档可见性 ==\n";
$r = createMemo($alice, '第一条公开笔记 #测试', 'public', $aliceCsrf);
checkStatus('alice 发布公开笔记成功', $r, 302);
$id1 = memoIdFromRedirect($r);

$r = createMemo($alice, '仅登录可见的笔记 内部 #内部', 'login', $aliceCsrf);
checkStatus('alice 发布仅登录笔记成功', $r, 302);
$id2 = memoIdFromRedirect($r);

$r = createMemo($alice, '只给自己看的私密笔记 #秘密', 'private', $aliceCsrf);
checkStatus('alice 发布仅自己笔记成功', $r, 302);
$id3 = memoIdFromRedirect($r);

$r = createMemo($alice, '稍后由站长删除的公开笔记', 'public', $aliceCsrf);
checkStatus('alice 发布待站长删除的公开笔记', $r, 302);
$id4 = memoIdFromRedirect($r);

checkStatus('空正文被拒绝', createMemo($alice, '   ', 'public', $aliceCsrf), 422);
$tooLong = str_repeat('a', 10001);
$r = createMemo($alice, $tooLong, 'public', $aliceCsrf);
checkStatus('超过 10000 字被拒绝', $r, 422);
checkContains('超长提示', $r, '10,000');
$r = createMemo($alice, '非法可见性', 'weird', $aliceCsrf);
checkStatus('非法可见性被拒绝', $r, 422);

$r = $alice->get('/m/' . $id1);
checkStatus('作者查看公开笔记详情 200', $r, 200);
checkContains('详情页显示正文', $r, '第一条公开笔记');
checkContains('详情页显示作者显示名', $r, 'alice');
checkNotContains('公开笔记不显示可见性标签', $r, 'badge-vis');
checkContains('详情页包含该笔记卡片', $r, 'id="memo-' . $id1 . '"');
checkContains('详情页有复制链接按钮及绝对 URL', $r, 'data-copy-url="' . $appUrl . '/m/' . $id1 . '"');

$r = $alice->get('/');
checkContains('登录用户时间线只出现自己的私密笔记', $r, '只给自己看的私密笔记');
checkContains('时间线按日期分组显示「今天」', $r, '>今天</h2>');
checkContains('非公开笔记显示可见性标签「仅登录」', $r, '仅登录');
checkContains('非公开笔记显示可见性标签「仅自己」', $r, '仅自己');

$guestHome = $visitor->get('/');
checkStatus('访客访问时间线 200', $guestHome, 200);
checkContains('访客时间线显示公开笔记', $guestHome, '第一条公开笔记');
checkContains('访客时间线显示作者显示名', $guestHome, 'alice');
checkContains('访客时间线显示日期分组', $guestHome, '>今天</h2>');
checkNotContains('访客时间线不显示仅登录笔记内容', $guestHome, '仅登录可见的笔记');
checkNotContains('访客时间线不显示仅自己笔记内容', $guestHome, '只给自己看的私密笔记');
checkNotContains('访客时间线不链接仅登录笔记', $guestHome, 'href="/m/' . $id2 . '"');
checkNotContains('访客时间线不链接仅自己笔记', $guestHome, 'href="/m/' . $id3 . '"');
checkContains('访客首页有登录/注册入口', $guestHome, 'href="/login"');

checkStatus('访客查看公开笔记永久链接 200', $visitor->get('/m/' . $id1), 200);
$g2 = $visitor->get('/m/' . $id2);
checkStatus('访客访问仅登录笔记永久链接 404', $g2, 404);
checkNotContains('404 页面不泄露笔记内容', $g2, '仅登录可见的笔记');
$g3 = $visitor->get('/m/' . $id3);
checkStatus('访客访问仅自己笔记永久链接 404', $g3, 404);
checkNotContains('404 页面不泄露私密内容', $g3, '只给自己看的私密笔记');
checkStatus('访客访问不存在的笔记 404', $visitor->get('/m/999999'), 404);
checkStatus('不存在的用户主页 404', $visitor->get('/u/nosuchuser'), 404);

$s = $visitor->get('/search?q=' . rawurlencode('内部'));
checkStatus('访客搜索仅登录笔记关键词 200', $s, 200);
checkNotContains('搜索不泄露仅登录笔记', $s, '仅登录可见的笔记');
checkContains('搜索无结果展示空状态', $s, '没有找到匹配的笔记');
$s = $visitor->get('/search?q=' . rawurlencode('私密'));
checkNotContains('搜索不泄露仅自己笔记', $s, '只给自己看的私密笔记');
$s = $visitor->get('/search?q=' . rawurlencode('公开'));
checkContains('访客搜索命中公开笔记', $s, '第一条公开笔记');
checkNotContains('访客搜索不包含私密笔记', $s, '只给自己看的私密笔记');
$s = $visitor->get('/search?q=' . rawurlencode('alice'));
checkContains('搜索可命中作者用户名', $s, '第一条公开笔记');
checkNotContains('按作者搜索不泄露不可见笔记', $s, '仅登录可见的笔记');
$s = $visitor->get('/search?q=' . rawurlencode('测试'));
checkContains('搜索命中标签文本', $s, '第一条公开笔记');

$t = $visitor->get('/?tag=' . rawurlencode('测试'));
checkStatus('标签筛选 200', $t, 200);
checkContains('标签筛选命中公开笔记', $t, '第一条公开笔记');
$t = $visitor->get('/?tag=' . rawurlencode('内部'));
checkNotContains('访客标签筛选不泄露仅登录笔记', $t, '仅登录可见的笔记');

$p = $visitor->get('/u/alice');
checkStatus('访客查看 alice 主页 200', $p, 200);
checkContains('用户主页显示公开笔记', $p, '第一条公开笔记');
checkNotContains('访客用户主页不含仅登录笔记', $p, '仅登录可见的笔记');
checkNotContains('访客用户主页不含仅自己笔记', $p, '只给自己看的私密笔记');
checkContains('用户主页显示可见笔记数量', $p, '2 条可见笔记');

$bobHome = $bob->get('/');
checkContains('登录用户可看到他人仅登录笔记', $bobHome, '仅登录可见的笔记');
checkNotContains('登录用户看不到他人仅自己笔记', $bobHome, '只给自己看的私密笔记');
checkStatus('登录用户访问他人仅登录笔记 200', $bob->get('/m/' . $id2), 200);
checkStatus('登录用户访问他人仅自己笔记 404', $bob->get('/m/' . $id3), 404);
$bobAlice = $bob->get('/u/alice');
checkContains('登录用户查看他人主页含仅登录笔记', $bobAlice, '仅登录可见的笔记');
checkNotContains('登录用户查看他人主页不含仅自己笔记', $bobAlice, '只给自己看的私密笔记');

// ---------------------------------------------------------------------------
echo "\n== E. 权限矩阵与归属校验 ==\n";
$bobCsrf = csrfFrom($bob->get('/'));
checkStatus('普通用户访问他人编辑页 403', $bob->get('/memos/' . $id1 . '/edit'), 403);
checkStatus('普通用户提交编辑他人笔记 403', $bob->post('/memos/' . $id1, ['_csrf' => $bobCsrf, 'content' => '被篡改', 'visibility' => 'public']), 403);
checkStatus('普通用户置顶他人笔记 403', $bob->post('/memos/' . $id1 . '/pin', ['_csrf' => $bobCsrf]), 403);
checkStatus('普通用户删除他人公开笔记 403', $bob->post('/memos/' . $id1 . '/delete', ['_csrf' => $bobCsrf]), 403);
checkStatus('普通用户删除他人仅自己笔记 404', $bob->post('/memos/' . $id3 . '/delete', ['_csrf' => $bobCsrf]), 404);
$r = $visitor->get('/m/' . $id1);
checkContains('越权删除后笔记仍然存在', $r, '第一条公开笔记');
checkNotContains('越权编辑后内容未被修改', $r, '被篡改');

checkStatus('普通用户访问 /admin 返回 403', $bob->get('/admin'), 403);
$guestAdmin = $visitor->get('/admin');
checkStatus('访客访问 /admin 跳转登录', $guestAdmin, 302);
check('访客 /admin 重定向到登录页', str_starts_with((string) $guestAdmin->location(), '/login'), (string) $guestAdmin->location());
checkStatus('站长访问 /admin 200', $owner->get('/admin'), 200);
checkContains('后台页正常渲染', $owner->get('/admin'), '管理后台');

$ownerCsrf = csrfFrom($owner->get('/'));
checkStatus('站长可查看他人仅登录笔记', $owner->get('/m/' . $id2), 200);
$ownPriv = $owner->get('/m/' . $id3);
checkStatus('站长访问他人仅自己笔记也是 404', $ownPriv, 404);
checkNotContains('站长 404 不泄露私密内容', $ownPriv, '只给自己看的私密笔记');
checkStatus('站长无法编辑他人笔记 403', $owner->get('/memos/' . $id1 . '/edit'), 403);
checkStatus('站长无法置顶他人笔记 403', $owner->post('/memos/' . $id1 . '/pin', ['_csrf' => $ownerCsrf]), 403);
$r = $owner->post('/memos/' . $id3 . '/delete', ['_csrf' => $ownerCsrf]);
checkStatus('站长无法删除他人仅自己笔记 404', $r, 404);
checkStatus('私密笔记仍归作者可见', $alice->get('/m/' . $id3), 200);
$r = $owner->post('/memos/' . $id4 . '/delete', ['_csrf' => $ownerCsrf]);
checkStatus('站长可删除可见范围内他人笔记', $r, 302);
checkStatus('被站长删除的笔记永久链接 404', $visitor->get('/m/' . $id4), 404);
$ownerHome = $owner->get('/');
checkContains('删除成功 Flash 提示', $ownerHome, '已删除');
checkNotContains('Flash 只展示一次', $owner->get('/'), '已删除');

$beforeCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
try {
    $pdo->exec("UPDATE users SET role = 'user' WHERE username = 'owner'");
    $lastOwnerProtected = false;
} catch (PDOException $e) {
    $lastOwnerProtected = true;
}
check('数据库层约束禁止降级最后一名 owner', $lastOwnerProtected);
try {
    $pdo->exec("DELETE FROM users WHERE username = 'owner'");
    $lastOwnerDeleteProtected = false;
} catch (PDOException $e) {
    $lastOwnerDeleteProtected = true;
}
check('数据库层约束禁止删除最后一名 owner', $lastOwnerDeleteProtected);
check('owner 账号仍存在', (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === $beforeCount);

// ---------------------------------------------------------------------------
echo "\n== F. 编辑、置顶、标签筛选与列表置顶 ==\n";
$editPage = $alice->get('/memos/' . $id1 . '/edit');
checkStatus('作者可打开自己的编辑页', $editPage, 200);
checkContains('编辑页回填正文', $editPage, '第一条公开笔记');
$r = $alice->post('/memos/' . $id1, ['_csrf' => $aliceCsrf, 'content' => '更新后的公开笔记 #新标签', 'visibility' => 'public']);
checkStatus('作者保存编辑成功', $r, 302);
check('保存后跳回永久链接', $r->location() === '/m/' . $id1);
$r = $visitor->get('/m/' . $id1);
checkContains('永久链接显示更新后的正文', $r, '更新后的公开笔记');
checkNotContains('旧正文已被替换', $r, '第一条公开笔记');
checkContains('正文中的标签渲染为链接', $r, 'href="/?tag=' . rawurlencode('新标签') . '"');

checkContains('新标签筛选命中', $visitor->get('/?tag=' . rawurlencode('新标签')), '更新后的公开笔记');
checkNotContains('旧标签筛选不再命中', $visitor->get('/?tag=' . rawurlencode('测试')), '更新后的公开笔记');

$r = $alice->post('/memos/' . $id1 . '/pin', ['_csrf' => $aliceCsrf]);
checkStatus('作者置顶自己的笔记', $r, 302);
$r = $visitor->get('/');
checkContains('时间线出现置顶分组', $r, 'memo-group-pinned');
checkContains('置顶笔记带置顶标识', $r, 'badge-pin');
$posPinned = strpos($r->body, 'memo-group-pinned');
$posCard = strpos($r->body, 'id="memo-' . $id1 . '"');
check('置顶笔记位于时间线顶部区域', $posPinned !== false && $posCard !== false && $posCard > $posPinned);
$r = $alice->post('/memos/' . $id1 . '/pin', ['_csrf' => $aliceCsrf]);
checkStatus('作者取消置顶', $r, 302);
checkNotContains('取消置顶后不再出现置顶分组', $visitor->get('/'), 'memo-group-pinned');

$r = $alice->post('/memos/' . $id1, ['_csrf' => $aliceCsrf, 'content' => '更新后的公开笔记 #新标签', 'visibility' => 'private']);
checkStatus('作者将公开笔记改为仅自己', $r, 302);
checkStatus('改为仅自己后访客访问 404', $visitor->get('/m/' . $id1), 404);
checkStatus('改为仅自己后站长访问 404', $owner->get('/m/' . $id1), 404);
checkStatus('改为仅自己后其他登录用户访问 404', $bob->get('/m/' . $id1), 404);
checkStatus('作者本人仍可访问', $alice->get('/m/' . $id1), 200);
$r = $alice->post('/memos/' . $id1, ['_csrf' => $aliceCsrf, 'content' => '更新后的公开笔记 #新标签', 'visibility' => 'public']);
checkStatus('作者将笔记改回公开', $r, 302);
checkStatus('改回公开后访客可访问', $visitor->get('/m/' . $id1), 200);

// ---------------------------------------------------------------------------
echo "\n== G. 账户设置、改名的作者名同步与 XSS 转义 ==\n";
$r = $alice->post('/account', ['_csrf' => $aliceCsrf, 'display_name' => '爱丽丝']);
checkStatus('修改显示名成功', $r, 302);
$r = $visitor->get('/');
checkContains('改名后作者名同步更新到笔记卡片', $r, '爱丽丝');
checkContains('用户名保持原样', $r, '@alice');
$r = $visitor->get('/u/alice');
checkContains('改名后用户主页显示新名字', $r, '爱丽丝');

$r = $alice->post('/account', ['_csrf' => $aliceCsrf, 'display_name' => '<b>bold</b>']);
checkStatus('显示名允许保存普通字符', $r, 302);
$r = $visitor->get('/');
checkContains('显示名在页面中被 HTML 转义', $r, '&lt;b&gt;bold&lt;/b&gt;');
checkNotContains('显示名不会注入原始标签', $r, 'class="author-name">' . '<b>bold</b>');
$r = $alice->post('/account', ['_csrf' => $aliceCsrf, 'display_name' => '爱丽丝']);
checkStatus('显示名恢复', $r, 302);
$r = $alice->post('/account', ['_csrf' => $aliceCsrf, 'display_name' => '']);
checkStatus('空显示名被拒绝', $r, 422);

$r = createMemo($alice, "<script>alert('xss')</script> #xss测试", 'public', $aliceCsrf);
checkStatus('发布含脚本标签的笔记', $r, 302);
$idXss = memoIdFromRedirect($r);
$xssHome = $visitor->get('/');
checkNotContains('笔记正文脚本标签被转义', $xssHome, "<script>alert('xss')</script>");
checkContains('笔记正文脚本标签以实体显示', $xssHome, '&lt;script&gt;');
$alice->post('/memos/' . $idXss . '/delete', ['_csrf' => $aliceCsrf]);

// ---------------------------------------------------------------------------
echo "\n== H. 数据库会话、30 天有效、改密吊销其他会话 ==\n";
$aliceSessions = $pdo->query("SELECT s.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'alice' ORDER BY s.id")->fetchAll();
check('alice 至少有 2 个活跃会话（双设备）', count(array_filter($aliceSessions, static fn ($s) => $s['revoked_at'] === null)) >= 2);
$sessionSample = $aliceSessions[0] ?? null;
check('会话表只存 64 位 sha256 哈希', is_array($sessionSample) && preg_match('/^[0-9a-f]{64}$/', (string) $sessionSample['token_hash']) === 1);
$lifetimeOk = true;
foreach ($aliceSessions as $s) {
    if (strtotime($s['expires_at'] . ' UTC') - strtotime($s['created_at'] . ' UTC') !== 2592000) {
        $lifetimeOk = false;
    }
}
check('会话绝对有效期为 30 天', $lifetimeOk);
$rawToken = sessionTokenFromJar($alice->jar);
check('Cookie 中存在原始会话令牌', is_string($rawToken) && strlen($rawToken) === 64);
$matching = dbRow($pdo, 'SELECT * FROM sessions WHERE token_hash = ?', [hash('sha256', (string) $rawToken)]);
check('数据库按 sha256(token) 能查到会话且不存明文', is_array($matching) && $matching['token_hash'] !== $rawToken);

$aliceRestarted = $alice->cloneClient();
checkStatus('模拟重启浏览器（复用 Cookie）仍保持登录', $aliceRestarted->get('/account'), 200);

$ap = $alice->get('/account/password');
checkStatus('打开改密页 200', $ap, 200);
$aliceCsrfPwd = csrfFrom($ap);
$r = $alice->post('/account/password', ['_csrf' => $aliceCsrfPwd, 'current_password' => 'WrongOld123', 'new_password' => 'AliceNewPass123!', 'new_password_confirm' => 'AliceNewPass123!']);
checkStatus('当前密码错误无法改密', $r, 422);
checkContains('改密错误提示', $r, '当前密码不正确');
$r = $alice->post('/account/password', ['_csrf' => $aliceCsrfPwd, 'current_password' => 'AlicePass123!', 'new_password' => 'AliceNewPass123!', 'new_password_confirm' => 'AliceNewPass123!']);
checkStatus('改密成功跳转', $r, 302);
check('改密后轮换当前会话 Cookie', $r->header('set-cookie') !== null && str_contains((string) $r->header('set-cookie'), 'memos_session='));
$newToken = sessionTokenFromJar($alice->jar);
check('当前设备获得新会话令牌', is_string($newToken) && $newToken !== $rawToken);
checkStatus('当前设备改密后仍保持登录', $alice->get('/account'), 200);
$oldSessions = $pdo->query("SELECT s.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'alice' AND s.revoked_at IS NULL")->fetchAll();
check('改密后本人仅剩 1 个活跃会话', count($oldSessions) === 1);
$otherDevice = $alice2->get('/account');
checkStatus('其他设备旧会话立即失效（302 跳登录）', $otherDevice, 302);
check('失效会话被重定向到登录页', str_starts_with((string) $otherDevice->location(), '/login'));
checkContains('旧设备变为访客视角', $alice2->get('/'), 'href="/login"');

$pwLogin = new TestHttpClient($baseUrl);
$lp = $pwLogin->get('/login');
$r = $pwLogin->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'alice', 'password' => 'AlicePass123!']);
checkStatus('旧密码无法再登录（401）', $r, 401);
$lp = $pwLogin->get('/login');
$r = $pwLogin->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'alice', 'password' => 'AliceNewPass123!']);
checkStatus('新密码可以登录', $r, 302);

// ---------------------------------------------------------------------------
echo "\n== I. 重置密码、强制改密与禁用用户的会话失效 ==\n";
$loginBob = new TestHttpClient($baseUrl);
$lp = $loginBob->get('/login');
$r = $loginBob->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'bob', 'password' => 'BobPass123!']);
checkStatus('bob 登录成功（旧会话）', $r, 302);
checkStatus('bob 旧会话可访问账户页', $loginBob->get('/account'), 200);

$reset = runAdminHelper('reset-password', 'bob');
check('重置密码服务生成临时密码', ($reset['json']['ok'] ?? false) === true && !empty($reset['json']['temporary_password']), $reset['raw'] ?? '');
$tempPassword = (string) ($reset['json']['temporary_password'] ?? '');
check('重置密码后标记 must_change_password', (int) (dbRow($pdo, "SELECT must_change_password FROM users WHERE username = 'bob'")['must_change_password'] ?? 0) === 1);
$r = $loginBob->get('/account');
checkStatus('重置密码后旧会话立即失效', $r, 302);
check('旧会话被重定向到登录页', str_starts_with((string) $r->location(), '/login'));
check('重置密码吊销 bob 全部会话', (int) (dbRow($pdo, "SELECT COUNT(*) AS c FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'bob' AND s.revoked_at IS NULL")['c'] ?? -1) === 0);
$tryOldClient = new TestHttpClient($baseUrl);
$lp = $tryOldClient->get('/login');
$tryOld = $tryOldClient->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'bob', 'password' => 'BobPass123!']);
checkStatus('重置后旧密码无法登录', $tryOld, 401);

$bob2 = new TestHttpClient($baseUrl);
$lp = $bob2->get('/login');
$r = $bob2->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'bob', 'password' => $tempPassword]);
checkStatus('临时密码登录后被要求强制改密', $r, 302);
check('强制改密跳转改密页', $r->location() === '/account/password');
checkStatus('强制改密前访问首页被拦截', $bob2->get('/'), 302);
check('强制改密拦截跳转改密页', $bob2->get('/')->location() === '/account/password');

$bobPwdPage = $bob2->get('/account/password');
checkStatus('强制改密页可访问', $bobPwdPage, 200);
checkContains('强制改密页显示说明', $bobPwdPage, '首次登录或密码已被重置');
$bobCsrf2 = csrfFrom($bobPwdPage);
$blockedPost = $bob2->post('/memos', ['_csrf' => $bobCsrf2, 'content' => 'x', 'visibility' => 'public']);
checkStatus('强制改密前无法发布笔记（被重定向）', $blockedPost, 302);
check('强制改密拦截发布并跳转改密页', $blockedPost->location() === '/account/password');
check('强制改密前发布未产生数据', (int) $pdo->query("SELECT COUNT(*) FROM memos m JOIN users u ON u.id = m.user_id WHERE u.username = 'bob'")->fetchColumn() === 0);

$r = $bob2->post('/account/password', ['_csrf' => $bobCsrf2, 'current_password' => $tempPassword, 'new_password' => 'BobNewPass123!', 'new_password_confirm' => 'BobNewPass123!']);
checkStatus('强制改密提交成功', $r, 302);
check('强制改密后回到首页', $r->location() === '/');
check('强制改密后清除标记', (int) dbRow($pdo, "SELECT must_change_password FROM users WHERE username = 'bob'")['must_change_password'] === 0);
checkStatus('强制改密后可正常访问首页', $bob2->get('/'), 200);
checkStatus('强制改密后可访问账户页', $bob2->get('/account'), 200);

$carolSessionBefore = (int) (dbRow($pdo, "SELECT COUNT(*) AS c FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'carol' AND s.revoked_at IS NULL")['c'] ?? 0);
check('carol 初始存在活跃会话', $carolSessionBefore >= 1);
checkStatus('carol 会话初始有效', $carol->get('/account'), 200);
$disable = runAdminHelper('disable', 'carol');
check('禁用用户服务成功', ($disable['json']['ok'] ?? false) === true, $disable['raw'] ?? '');
$r = $carol->get('/account');
checkStatus('被禁用用户旧会话立即失效', $r, 302);
check('禁用后旧会话重定向登录页', str_starts_with((string) $r->location(), '/login'));
check('禁用用户吊销全部会话', (int) (dbRow($pdo, "SELECT COUNT(*) AS c FROM sessions s JOIN users u ON u.id = s.user_id WHERE u.username = 'carol' AND s.revoked_at IS NULL")['c'] ?? -1) === 0);
$disClient = new TestHttpClient($baseUrl);
$lp = $disClient->get('/login');
$disLogin = $disClient->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'carol', 'password' => 'CarolPass123!']);
checkStatus('被禁用用户无法登录', $disLogin, 403);
checkContains('被禁用登录提示', $disLogin, '账号已被禁用');
$protect = runAdminHelper('disable', 'owner');
check('服务层禁止禁用 owner', ($protect['json']['ok'] ?? true) === false);

// ---------------------------------------------------------------------------
echo "\n== J. CSRF、Origin 校验与登出 ==\n";
$fresh = new TestHttpClient($baseUrl);
$r = $fresh->post('/login', ['username' => 'alice', 'password' => 'AliceNewPass123!']);
checkStatus('缺少 CSRF Token 的 POST 被拒绝（403）', $r, 403);
$aliceCsrfNow = csrfFrom($alice->get('/'));
$r = $alice->post('/account', ['_csrf' => $aliceCsrfNow, 'display_name' => '爱丽丝'], ['Origin: https://evil.example']);
checkStatus('Origin 跨站 POST 被拒绝（403）', $r, 403);
$r = $alice->post('/account', ['_csrf' => $aliceCsrfNow, 'display_name' => '爱丽丝'], ['Sec-Fetch-Site: cross-site']);
checkStatus('Sec-Fetch-Site: cross-site POST 被拒绝（403）', $r, 403);
$r = $alice->post('/account', ['_csrf' => $aliceCsrfNow, 'display_name' => '爱丽丝'], ['Origin: ' . $appUrl, 'Sec-Fetch-Site: same-origin']);
checkStatus('同源 Origin + Sec-Fetch-Site 的 POST 正常', $r, 302);

$logoutClient = $alice->cloneClient();
$tokenBeforeLogout = sessionTokenFromJar($logoutClient->jar);
$logoutCsrf = csrfFrom($logoutClient->get('/'));
$r = $logoutClient->post('/logout', []);
checkStatus('登出缺少 CSRF 被拒绝（403）', $r, 403);
$r = $logoutClient->post('/logout', ['_csrf' => $logoutCsrf]);
checkStatus('登出成功（302）', $r, 302);
check('登出跳转首页', $r->location() === '/');
checkStatus('登出后访问账户页跳转登录', $logoutClient->get('/account'), 302);
check('登出后会话记录已吊销', $tokenBeforeLogout !== null && dbRow($pdo, 'SELECT revoked_at FROM sessions WHERE token_hash = ?', [hash('sha256', $tokenBeforeLogout)])['revoked_at'] !== null);
// The logout test clones alice's cookie jar, so it revokes alice's own session token too; sign alice back in for later UI checks.
$aliceLoginPage = $alice->get('/login');
$r = $alice->post('/login', ['_csrf' => csrfFrom($aliceLoginPage), 'username' => 'alice', 'password' => 'AliceNewPass123!']);
checkStatus('登出测试后 alice 重新登录成功（302）', $r, 302);

// ---------------------------------------------------------------------------
echo "\n== K. 发布频率限制与分页 ==\n";
// carol was disabled; re-enable directly through service helper is not exposed, use bob instead.
$bobCsrf2 = csrfFrom($bob2->get('/memos/new'));
$createdIds = [];
for ($i = 1; $i <= 20; $i++) {
    $r = createMemo($bob2, "分页测试笔记 {$i} #分页", 'public', $bobCsrf2);
    if ($r->status !== 302) {
        check("第 {$i} 条笔记发布成功", false, 'status=' . $r->status);
        break;
    }
    $createdIds[] = memoIdFromRedirect($r);
}
check('bob 连续发布 20 条笔记成功', count($createdIds) === 20);
$r = createMemo($bob2, '第 21 条笔记应被限流', 'public', $bobCsrf2);
checkStatus('每小时第 21 条发布被限流（429）', $r, 429);
check('发布限流返回 Retry-After', $r->header('retry-after') !== null);
checkContains('发布限流提示', $r, '发布过于频繁');
$page1 = $visitor->get('/');
checkStatus('时间线第一页 200', $page1, 200);
checkContains('时间线出现分页控件', $page1, 'class="pagination"');
checkContains('第一页有下一页链接', $page1, 'page=2');
checkContains('第一页显示页数信息', $page1, '第 1 /');
$page2 = $visitor->get('/?page=2');
checkStatus('时间线第二页 200', $page2, 200);
checkContains('第二页仍显示公开笔记', $page2, '更新后的公开笔记');
checkContains('第二页显示第 2 页标记', $page2, '第 2 /');

// ---------------------------------------------------------------------------
echo "\n== M. 站长密码恢复（recovery_token、限流与会话吊销） ==\n";
$recoverDefault = $visitor->get('/owner/recover');
checkStatus('默认未配置 recovery_token 时恢复页可访问（200）', $recoverDefault, 200);
checkContains('默认恢复页提示未启用', $recoverDefault, '站长密码恢复未启用');
checkNotContains('未启用时恢复页不显示恢复表单', $recoverDefault, 'name="recovery_token"');

$recoveryToken = 'recover-' . bin2hex(random_bytes(12));
$configValues['recovery_token'] = $recoveryToken;
$written = @file_put_contents($configFile, "<?php\n\n// Generated by the /install wizard. Do not commit this file.\nreturn " . var_export($configValues, true) . ";\n", LOCK_EX);
check('测试中写入 recovery_token 成功', $written !== false);
$recoverPage = $visitor->get('/owner/recover');
checkStatus('配置 recovery_token 后恢复页可用（200）', $recoverPage, 200);
checkContains('恢复页显示恢复口令输入框', $recoverPage, 'name="recovery_token"');
checkContains('恢复页显示新密码输入框', $recoverPage, 'name="new_password"');
checkContains('恢复页提示重置后全部会话失效', $recoverPage, '全部登录会话都会失效');

$recoverClient = new TestHttpClient($baseUrl);
$rcPage = $recoverClient->get('/owner/recover');
$rcCsrf = csrfFrom($rcPage);
$ownerOldToken = sessionTokenFromJar($owner->jar);
check('恢复前站长存在活跃会话', is_string($ownerOldToken));
$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => 'wrong-token-000000000000000000000000', 'new_password' => 'OwnerReset123!', 'new_password_confirm' => 'OwnerReset123!']);
checkStatus('错误恢复口令被拒绝（422）', $r, 422);
checkContains('恢复口令错误提示统一措辞', $r, '恢复口令不正确或未启用密码恢复');
$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => $recoveryToken, 'new_password' => 'short', 'new_password_confirm' => 'short']);
checkStatus('恢复时弱密码被拒绝（422）', $r, 422);
$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => $recoveryToken, 'new_password' => 'OwnerReset123!', 'new_password_confirm' => 'OwnerReset123!']);
checkStatus('正确恢复口令重置站长密码成功（302）', $r, 302);
check('恢复成功跳转登录页', $r->location() === '/login');
$oldOwnerCheck = $owner->get('/account');
checkStatus('恢复成功后站长旧会话立即失效', $oldOwnerCheck, 302);
check('旧会话被重定向到登录页', str_starts_with((string) $oldOwnerCheck->location(), '/login'));
check('恢复后旧会话记录已吊销', dbRow($pdo, 'SELECT revoked_at FROM sessions WHERE token_hash = ?', [hash('sha256', $ownerOldToken)])['revoked_at'] !== null);

$loginOldOwner = new TestHttpClient($baseUrl);
$lp = $loginOldOwner->get('/login');
$r = $loginOldOwner->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'owner', 'password' => 'OwnerPass123!']);
checkStatus('恢复后旧站长密码无法登录（401）', $r, 401);
$ownerRelogin = new TestHttpClient($baseUrl);
$lp = $ownerRelogin->get('/login');
$r = $ownerRelogin->post('/login', ['_csrf' => csrfFrom($lp), 'username' => 'owner', 'password' => 'OwnerReset123!']);
checkStatus('恢复后新站长密码可以登录（302）', $r, 302);
check('重置后的站长仍为 owner', (string) dbRow($pdo, 'SELECT role FROM users WHERE username = ?', ['owner'])['role'] === 'owner');

$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => 'wrong-token-000000000000000000000000', 'new_password' => 'Whatever123!', 'new_password_confirm' => 'Whatever123!']);
checkStatus('恢复接口第 4 次尝试仍处理（422）', $r, 422);
$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => 'wrong-token-000000000000000000000000', 'new_password' => 'Whatever123!', 'new_password_confirm' => 'Whatever123!']);
checkStatus('恢复接口第 5 次尝试仍处理（422）', $r, 422);
$r = $recoverClient->post('/owner/recover', ['_csrf' => $rcCsrf, 'recovery_token' => $recoveryToken, 'new_password' => 'OwnerReset456!', 'new_password_confirm' => 'OwnerReset456!']);
checkStatus('恢复接口超过每小时 5 次被限流（429）', $r, 429);
check('恢复限流响应带 Retry-After', $r->header('retry-after') !== null);
checkContains('恢复限流提示', $r, '尝试过于频繁');

// ---------------------------------------------------------------------------
echo "\n== L. 登录失败锁定与伪造 IP 头 ==\n";
$lock = new TestHttpClient($baseUrl);
$lp = $lock->get('/login');
$lockCsrf = csrfFrom($lp);
for ($i = 1; $i <= 5; $i++) {
    $r = $lock->post('/login', ['_csrf' => $lockCsrf, 'username' => 'nobody', 'password' => 'WrongPassword1']);
    if ($i < 5) {
        checkStatus("第 {$i} 次失败登录返回 401", $r, 401);
    }
}
$r = $lock->post('/login', ['_csrf' => $lockCsrf, 'username' => 'alice', 'password' => 'AliceNewPass123!']);
checkStatus('连续 5 次失败后正确密码也被锁定（429）', $r, 429);
check('锁定响应包含 Retry-After', $r->header('retry-after') !== null);
checkContains('锁定提示', $r, '登录失败次数过多');
$r = $lock->post('/login', ['_csrf' => $lockCsrf, 'username' => 'alice', 'password' => 'AliceNewPass123!'], ['X-Forwarded-For: 203.0.113.77']);
checkStatus('未配置 TRUSTED_PROXY 时伪造 X-Forwarded-For 无法绕过锁定', $r, 429);

// ---------------------------------------------------------------------------
echo "\n== O. M1 界面改版：顶栏 / 内联编辑器 / 卡片操作组 / 头衔预留 / 注册开关 ==\n";
$guestUi = $visitor->get('/');
$guestBar = appBarHtml($guestUi->body);
check('顶栏包含品牌与搜索框', str_contains($guestBar, 'class="brand"') && str_contains($guestBar, 'name="q"'));
check('顶栏搜索框内嵌图标提交按钮且无独立「搜索」文字按钮', str_contains($guestBar, 'search-submit') && str_contains($guestBar, 'aria-label="提交搜索"') && preg_match('/<button[^>]*>\s*搜索\s*<\/button>/u', $guestBar) !== 1);
check('顶栏搜索框含清除按钮', str_contains($guestBar, 'js-search-clear'));
check('顶栏含主题切换与手机搜索图标按钮', str_contains($guestBar, 'js-theme-toggle') && str_contains($guestBar, 'js-search-toggle'));
check('未登录顶栏含登录与注册按钮（注册开放时）', str_contains($guestBar, 'href="/login"') && str_contains($guestBar, 'href="/register"'));
check('顶栏移除平铺的写笔记/账户/后台/退出', !str_contains($guestBar, 'href="/memos/new"') && !str_contains($guestBar, 'href="/account"') && !str_contains($guestBar, '/logout') && !str_contains($guestBar, 'class="app-nav"'));
check('未登录首页不显示编辑器而显示「登录后即可发布笔记」提示条', !str_contains($guestUi->body, 'class="editor editor-home') && str_contains($guestUi->body, '登录后即可发布笔记'));
$guestFooter = footerHtml($guestUi->body);
check('页脚为紧凑单行纯文字（仅一个段落、单行容器）', substr_count($guestFooter, '<p') === 1 && str_contains($guestFooter, 'site-footer-line'));
check('页脚包含版权行与站点名', str_contains($guestFooter, '© ') && str_contains($guestFooter, '碎片笔记'));
checkStrNotContains('页脚不再逐项拆成多段', $guestFooter, '<p>©');
$loginPageOpen = $visitor->get('/login');
checkContains('注册开放时登录页保留注册链接', $loginPageOpen, 'href="/register"');

$ownerUi = $ownerRelogin->get('/');
$ownerBar = appBarHtml($ownerUi->body);
check('登录后顶栏显示头像芯片与下拉菜单', str_contains($ownerBar, 'avatar-chip') && str_contains($ownerBar, 'account-menu-panel') && str_contains($ownerBar, 'aria-haspopup="menu"'));
check('头像下拉菜单含账户设置 / 后台（owner）/ 退出登录', str_contains($ownerBar, 'href="/account"') && str_contains($ownerBar, 'href="/admin"') && str_contains($ownerBar, '退出登录'));
check('头像芯片在顶栏不显示头衔胶囊', !preg_match('/<button[^>]*class="avatar-chip.*?title-pill.*?<\/button>/s', $ownerBar));
$bobBar = appBarHtml($bob2->get('/')->body);
check('普通用户头像菜单不含后台入口', str_contains($bobBar, 'href="/account"') && !str_contains($bobBar, 'href="/admin"') && str_contains($bobBar, '退出登录'));
check('顶栏不再平铺写笔记入口', !str_contains($bobBar, 'href="/memos/new"'));

// Inline editor on home
checkContains('首页时间线顶部内嵌编辑器（登录态）', $ownerUi, 'class="editor editor-home');
checkContains('编辑器提交到 /memos 并回首页', $ownerUi, 'action="/memos"');
checkContains('编辑器含正文文本域 name="content"', $ownerUi, 'name="content"');
checkContains('编辑器含写 / 预览切换', $ownerUi, 'data-tab="preview"');
foreach (['bold', 'italic', 'strike', 'heading', 'sup', 'sub', 'quote', 'code', 'link', 'ul', 'ol', 'task', 'hr', 'table'] as $mdAction) {
    checkContains('格式工具栏包含 data-md=' . $mdAction, $ownerUi, 'data-md="' . $mdAction . '"');
}
checkNotContains('M1 不显示工具栏图片按钮', $ownerUi, 'data-md="image"');
checkContains('格式工具栏按钮带 aria-label 与 tooltip', $ownerUi, 'data-md="bold" aria-label="粗体" data-tooltip="粗体 (Ctrl+B)"');
checkContains('可见性按钮显示当前状态「公开」', $ownerUi, 'js-visibility-label">公开</span>');
checkContains('可见性菜单含三项固定副标题（公开）', $ownerUi, '所有人可见，出现在时间线、搜索与用户主页');
checkContains('可见性菜单含三项固定副标题（仅登录）', $ownerUi, '仅登录用户可见，访客访问链接会看到 404');
checkContains('可见性菜单含三项固定副标题（仅自己）', $ownerUi, '只有你自己可见（站长也不能查看）');
checkContains('编辑器含丢弃草稿按钮', $ownerUi, 'js-editor-discard');
checkContains('编辑器含发布主按钮', $ownerUi, 'js-editor-submit">发布</button>');
checkContains('手机折叠条「写点什么…」', $ownerUi, 'editor-collapsed-text">写点什么…');
checkContains('草稿按用户隔离 key', $ownerUi, 'data-draft-key="u' . (int) $pdo->query("SELECT id FROM users WHERE username = 'owner'")->fetchColumn() . ':new"');
checkContains('编辑器隐藏 redirect_to=/ 回首页', $ownerUi, 'name="redirect_to" value="/"');

// Other pages: write button returns to home editor, no editor there
$detailAsOwner = $ownerRelogin->get('/m/' . $id1);
checkContains('详情页提供写笔记按钮回到首页编辑器', $detailAsOwner, 'class="btn btn-primary btn-sm js-focus-editor" href="/#editor">写笔记</a>');
checkNotContains('详情页不显示内联编辑器', $detailAsOwner, 'class="editor editor-home');
checkContains('非首页登录后显示手机端写笔记 FAB', $detailAsOwner, 'fab-editor js-focus-editor');
$profileAsOwner = $ownerRelogin->get('/u/alice');
checkContains('用户主页提供写笔记按钮', $profileAsOwner, 'js-focus-editor');
$searchAsOwner = $ownerRelogin->get('/search?q=' . rawurlencode('公开'));
checkContains('搜索页提供写笔记按钮', $searchAsOwner, 'js-focus-editor');

// Card icon action group
$guestCard = cardHtml($visitor->get('/m/' . $id1)->body, $id1);
$guestOps = opsHtml($guestCard);
check('访客卡片右上操作组仅 1 个图标（复制链接）', substr_count($guestOps, 'class="icon-btn') === 1 && str_contains($guestOps, 'js-copy-link') && !str_contains($guestOps, 'js-edit-memo') && !str_contains($guestOps, 'js-pin-btn') && !str_contains($guestOps, 'js-delete-btn'));
check('复制链接图标带 aria-label 与 tooltip 文案', str_contains($guestOps, 'aria-label="复制链接"') && str_contains($guestOps, 'data-tooltip="复制链接"'));
check('复制链接数据为 站点地址/m/{id}', str_contains($guestOps, 'data-copy-url="' . $appUrl . '/m/' . $id1 . '"'));
checkNotContains('卡片底部不再有文字操作栏', $guestCard, 'memo-actions');
checkNotContains('卡片不存在「永久链接」按钮', $guestCard, '永久链接');
checkContains('点击卡片时间进入 /m/{id} 详情页', $guestCard, 'class="memo-time" href="/m/' . $id1 . '"');
checkContains('卡片时间使用 time 元素', $guestCard, '<time datetime=');

// bob's 20 pagination notes push earlier memos off page 1, so read author cards from detail pages.
$aliceCard1 = cardHtml($alice->get('/m/' . $id1)->body, $id1);
$aliceOps = opsHtml($aliceCard1);
check('作者本人卡片右上操作组为 4 个图标（复制/编辑/置顶/删除）', substr_count($aliceOps, 'class="icon-btn') === 4 && str_contains($aliceOps, 'js-copy-link') && str_contains($aliceOps, 'js-edit-memo') && str_contains($aliceOps, 'js-pin-btn') && str_contains($aliceOps, 'js-delete-btn'));
check('作者操作组顺序：复制 → 编辑 → 置顶 → 删除', strpos($aliceOps, 'js-copy-link') < strpos($aliceOps, 'js-edit-memo') && strpos($aliceOps, 'js-edit-memo') < strpos($aliceOps, 'js-pin-btn') && strpos($aliceOps, 'js-pin-btn') < strpos($aliceOps, 'js-delete-btn'));
check('编辑图标带 aria-label 与 tooltip', str_contains($aliceOps, 'js-edit-memo" href="/memos/' . $id1 . '/edit" data-tooltip="编辑" aria-label="编辑"'));
check('置顶图标带 aria-label 与 tooltip', str_contains($aliceOps, 'data-tooltip="置顶" aria-label="置顶"'));
check('删除图标最右且使用 error 色样式、带 tooltip', str_contains($aliceOps, 'icon-btn-danger js-delete-btn" data-tooltip="删除" aria-label="删除"') && strpos($aliceOps, 'js-delete-btn') > strpos($aliceOps, 'js-pin-btn'));
check('作者卡片内含原地切换的内联编辑器（保存 / 取消）', str_contains($aliceCard1, 'class="memo-edit" hidden') && str_contains($aliceCard1, 'js-edit-cancel') && str_contains($aliceCard1, 'js-editor-submit">保存</button>') && str_contains($aliceCard1, 'action="/memos/' . $id1 . '"'));
$aliceLoginCard = cardHtml($alice->get('/m/' . $id2)->body, $id2);
checkContains('仅登录笔记显示「仅登录」可见性标签', $aliceLoginCard, 'badge-vis">仅登录');
$alicePrivateCard = cardHtml($alice->get('/m/' . $id3)->body, $id3);
checkContains('仅自己笔记显示「仅自己」可见性标签', $alicePrivateCard, 'badge-vis">仅自己');
checkNotContains('公开笔记不显示可见性标签', $aliceCard1, 'badge-vis');

$ownerCard1 = cardHtml($ownerRelogin->get('/m/' . $id1)->body, $id1);
$ownerOps1 = opsHtml($ownerCard1);
check('owner 对他人可见笔记仅 2 个图标（复制 + 删除）', substr_count($ownerOps1, 'class="icon-btn') === 2 && str_contains($ownerOps1, 'js-copy-link') && str_contains($ownerOps1, 'js-delete-btn') && !str_contains($ownerOps1, 'js-edit-memo') && !str_contains($ownerOps1, 'js-pin-btn'));
$bobViewUi = $bob2->get('/m/' . $id1);
$bobOtherOps = opsHtml(cardHtml($bobViewUi->body, $id1));
check('普通用户对他人可见笔记仅 1 个图标（复制链接）', substr_count($bobOtherOps, 'class="icon-btn') === 1 && str_contains($bobOtherOps, 'js-copy-link'));

// Publish via inline editor: redirect_to=/ keeps the user on the timeline
$aliceCsrfNow2 = csrfFrom($alice->get('/m/' . $id1));
$r = $alice->post('/memos', ['_csrf' => $aliceCsrfNow2, 'content' => '首页编辑器发布的笔记 #编辑器', 'visibility' => 'login', 'redirect_to' => '/']);
checkStatus('首页内联编辑器发布成功（302）', $r, 302);
check('首页内联编辑器发布后回到首页', $r->location() === '/');
$afterInline = $alice->get('/');
checkContains('发布成功后首页 Toast/Flash 提示「已发布」', $afterInline, '已发布');
$inlineId = (int) $pdo->query("SELECT id FROM memos WHERE content LIKE '首页编辑器发布的笔记%' ORDER BY id DESC LIMIT 1")->fetchColumn();
check('首页内联编辑器发布按所选可见性入库', (string) dbRow($pdo, 'SELECT visibility FROM memos WHERE id = ?', [$inlineId])['visibility'] === 'login');
checkContains('新笔记出现在时间线顶部操作组为作者 4 图标', opsHtml(cardHtml($afterInline->body, $inlineId)), 'js-pin-btn');
$r = $alice->post('/memos', ['_csrf' => $aliceCsrfNow2, 'content' => '非法跳转测试', 'visibility' => 'public', 'redirect_to' => 'https://evil.example/phish']);
checkStatus('发布时外站 redirect_to 被忽略（仍成功）', $r, 302);
check('外站 redirect_to 回落到 /m/{id}', preg_match('#^/m/\d+$#', (string) $r->location()) === 1, (string) $r->location());
$evilId = (int) $pdo->query("SELECT id FROM memos WHERE content = '非法跳转测试' ORDER BY id DESC LIMIT 1")->fetchColumn();

// Pin / delete honour a safe same-site "return" target
$r = $alice->post('/memos/' . $inlineId . '/pin', ['_csrf' => $aliceCsrfNow2, 'return' => '/u/alice']);
checkStatus('置顶提交成功', $r, 302);
check('置顶后回到来源页 /u/alice', $r->location() === '/u/alice');
$pinnedUi = $alice->get('/');
$pinnedOps = opsHtml(cardHtml($pinnedUi->body, $inlineId));
checkContains('置顶激活时 aria-label 变为「取消置顶」', $pinnedOps, 'aria-label="取消置顶"');
checkContains('置顶激活时 tooltip 变为「取消置顶」且 aria-pressed=true', $pinnedOps, 'data-tooltip="取消置顶" aria-label="取消置顶" aria-pressed="true"');
checkContains('置顶激活时图标高亮 class is-active', $pinnedOps, 'js-pin-btn is-active');
$r = $alice->post('/memos/' . $inlineId . '/pin', ['_csrf' => $aliceCsrfNow2, 'return' => '/']);
check('取消置顶后回到首页', $r->location() === '/');
$r = $alice->post('/memos/' . $inlineId . '/delete', ['_csrf' => $aliceCsrfNow2, 'return' => '//evil.example']);
checkStatus('删除笔记成功', $r, 302);
check('删除时非法 return 回落到首页', $r->location() === '/');
$r = $alice->post('/memos/' . $evilId . '/delete', ['_csrf' => $aliceCsrfNow2, 'return' => '/u/alice']);
check('删除时合法 return 回到来源页', $r->location() === '/u/alice');

// Preview endpoint (same escaping pipeline as published content)
$previewResp = $alice->post('/preview', ['_csrf' => $aliceCsrfNow2, 'content' => "<script>alert('p')</script> **粗体** #标签"]);
$previewJson = json_decode($previewResp->body, true);
check('预览接口返回安全渲染后的 HTML', $previewResp->status === 200 && is_array($previewJson) && str_contains((string) ($previewJson['html'] ?? ''), '&lt;script&gt;') && !str_contains((string) ($previewJson['html'] ?? ''), '<script>'));
$guestPreview = $visitor->post('/preview', ['content' => 'x']);
check('未登录访客不能调用预览接口', in_array($guestPreview->status, [302, 401, 403], true) && json_decode($guestPreview->body, true) === null, 'status=' . $guestPreview->status);

// Title pill (v1.10 read-only reservation in M1)
$nowIso = gmdate('c');
dbExec($pdo, "INSERT INTO titles (name, color, created_at, updated_at) VALUES (?, 'rose', ?, ?)", ['<b>测试</b>头衔', $nowIso, $nowIso]);
$titleId = (int) $pdo->lastInsertId();
dbExec($pdo, 'UPDATE users SET title_id = ? WHERE username = ?', [$titleId, 'alice']);
$titleHomeUi = $visitor->get('/m/' . $id1);
$titleCard = cardHtml($titleHomeUi->body, $id1);
checkContains('头衔胶囊按白名单颜色类名渲染', $titleCard, 'class="title-pill title-rose"');
checkContains('头衔名称纯文本转义输出', $titleCard, '&lt;b&gt;测试&lt;/b&gt;头衔');
checkNotContains('头衔名称不解析为 HTML', $titleCard, '<b>测试</b>头衔');
check('作者行顺序为 显示名 → 头衔胶囊 → @用户名', strpos($titleCard, 'author-name') < strpos($titleCard, 'title-pill') && strpos($titleCard, 'title-pill') < strpos($titleCard, '@alice'));
$profileTitleUi = $visitor->get('/u/alice');
checkContains('用户主页头部渲染头衔胶囊', $profileTitleUi, 'title-pill title-rose');
$titleDetailUi = $visitor->get('/m/' . $id1);
checkContains('详情页作者行渲染头衔胶囊', $titleDetailUi, 'title-pill title-rose');
$bobCardUi = cardHtml($guestUi->body, (int) ($createdIds[count($createdIds) - 1] ?? 0));
checkNotContains('无头衔用户作者行不渲染胶囊', $bobCardUi, 'title-pill');
checkContains('无头衔用户作者行顺序保持 显示名 → @用户名', $bobCardUi, 'author-name');

// Registration switch: closing hides every register entry and blocks POST /register
dbExec($pdo, "INSERT INTO settings (key, value, updated_at) VALUES ('registration_open', '0', ?) ON CONFLICT(key) DO UPDATE SET value = '0'", [gmdate('c')]);
$closedHomeUi = $visitor->get('/');
$closedBarUi = appBarHtml($closedHomeUi->body);
check('关闭注册后顶栏只保留登录（无注册按钮）', str_contains($closedBarUi, 'href="/login"') && !str_contains($closedBarUi, 'href="/register"') && !str_contains($closedBarUi, 'register-link'));
checkNotContains('关闭注册后首页任何位置都不再出现注册入口', $closedHomeUi, 'href="/register"');
$closedLoginUi = $visitor->get('/login');
check('关闭注册后登录页隐藏注册链接', !str_contains($closedLoginUi->body, 'href="/register"') && !str_contains($closedLoginUi->body, '还没有账号'));
$closedRegUi = $visitor->get('/register');
checkStatus('关闭注册后 GET /register 显示暂停注册页（200）', $closedRegUi, 200);
checkContains('暂停注册页标题文案', $closedRegUi, '当前暂停注册');
checkNotContains('暂停注册页不渲染注册表单', $closedRegUi, 'name="password_confirm"');
$usersBeforeClosed = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$closedPostClient = new TestHttpClient($baseUrl);
$closedPostPage = $closedPostClient->get('/login');
$closedPost = $closedPostClient->post('/register', ['_csrf' => csrfFrom($closedPostPage), 'username' => 'blockeduser', 'password' => 'BlockedPass123!', 'password_confirm' => 'BlockedPass123!']);
check('关闭注册时 POST /register 被拒绝（403）且不创建账号', $closedPost->status === 403 && (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBeforeClosed, 'status=' . $closedPost->status);
dbExec($pdo, "UPDATE settings SET value = '1' WHERE key = 'registration_open'");
checkContains('后台重新开启注册后顶栏注册按钮立即恢复', appBarHtml($visitor->get('/')->body), 'href="/register"');

// Clean up injected title so the remaining sections see pristine data
dbExec($pdo, 'UPDATE users SET title_id = NULL WHERE username = ?', ['alice']);
dbExec($pdo, 'DELETE FROM titles WHERE id = ?', [$titleId]);

// ---------------------------------------------------------------------------
echo "\n== N. 删除 data/ 后回到未安装状态 ==\n";
// Release the test's own SQLite handle first (Windows locks open files).
$pdo = null;
gc_collect_cycles();
$removeTree = static function (string $dir) use (&$removeTree): void {
    if (!is_dir($dir)) {
        return;
    }
    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            $removeTree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};
$removeTree($basePath . '/data');
check('删除整个 data/ 目录后磁盘上不再存在配置与数据库', !is_dir($basePath . '/data'));
$resetClient = new TestHttpClient($baseUrl);
$afterReset = $resetClient->get('/');
checkStatus('删除 data/ 后访问首页直接渲染安装向导（200，不重定向）', $afterReset, 200);
checkContains('删除 data/ 后首页即安装页', $afterReset, '站点安装向导');
$reinstallPage = $resetClient->get('/install');
checkStatus('删除 data/ 后安装向导重新可用（200）', $reinstallPage, 200);
checkContains('重装页面包含站点地址字段', $reinstallPage, 'name="site_url"');
checkContains('重装页面包含站长用户名字段', $reinstallPage, 'name="username"');
checkNotContains('重装后旧站长数据不残留', $reinstallPage, 'OwnerReset');

// ---------------------------------------------------------------------------
echo "\n==========================================\n";
$passed = $totalChecks - count($failures);
echo "Acceptance checks: {$passed}/{$totalChecks} passed\n";
if ($failures !== []) {
    echo "Failures:\n";
    foreach ($failures as $failure) {
        echo " - {$failure}\n";
    }
    exit(1);
}
echo "ALL PASSED\n";
exit(0);
