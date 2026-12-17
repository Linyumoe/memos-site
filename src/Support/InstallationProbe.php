<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Self-probe used by the web installer to make sure the web server routes
 * dynamic paths and protects sensitive directories (SPEC v1.4).
 *
 * Only two fixed same-site paths are ever requested:
 *   A) GET {site}/__health                  -> 200 + "memos-health-ok"
 *   B) GET {site}/templates/home.html.twig  -> 404/403
 *
 * No user supplied URL is used for probing (SSRF-safe).
 */
final class InstallationProbe
{
    public const HEALTH_MARKER = 'memos-health-ok';
    public const PATH_HEALTH = '/__health';
    public const PATH_TEMPLATE = '/templates/home.html.twig';
    public const TIMEOUT_SECONDS = 3;

    public const STATE_GREEN = 'green';
    public const STATE_RED = 'red';
    public const STATE_YELLOW = 'yellow';
    public const STATE_SKIP = 'apache';

    /**
     * @return array{
     *   state: string,
     *   a: array{status: int|null, outcome: string, message: string},
     *   b: array{status: int|null, outcome: string, message: string},
     *   failed: list<string>,
     *   checked: bool
     * }
     */
    public static function check(?int $aStatus, ?string $aBody, ?int $bStatus): array
    {
        if ($aStatus === null) {
            $aOutcome = 'unknown';
            $aMessage = '无法探测 /__health（网络失败、超时或主机禁止外连）';
        } elseif ($aStatus === 200 && $aBody !== null && str_contains($aBody, self::HEALTH_MARKER)) {
            $aOutcome = 'pass';
            $aMessage = '页面路由已生效（/__health 返回固定标记）';
        } else {
            $aOutcome = 'fail';
            $aMessage = '页面路由未生效（缺少 try_files 规则）';
        }

        if ($bStatus === null) {
            $bOutcome = 'unknown';
            $bMessage = '无法探测 /templates/home.html.twig（网络失败、超时或主机禁止外连）';
        } elseif ($bStatus === 200) {
            $bOutcome = 'fail';
            $bMessage = '目录保护规则尚未生效，安装后 data/app.sqlite 会被直接下载';
        } elseif ($bStatus === 403 || $bStatus === 404) {
            $bOutcome = 'pass';
            $bMessage = '目录保护已生效（/templates/home.html.twig 返回 ' . $bStatus . '）';
        } else {
            $bOutcome = 'unknown';
            $bMessage = '目录保护探测返回异常状态（HTTP ' . $bStatus . '），无法判断';
        }

        if ($aOutcome === 'fail' || $bOutcome === 'fail') {
            $state = self::STATE_RED;
        } elseif ($aOutcome === 'unknown' || $bOutcome === 'unknown') {
            $state = self::STATE_YELLOW;
        } else {
            $state = self::STATE_GREEN;
        }

        $failed = [];
        if ($aOutcome === 'fail') {
            $failed[] = '探测 A（页面路由）：' . $aMessage;
        }
        if ($bOutcome === 'fail') {
            $failed[] = '探测 B（目录保护）：' . $bMessage;
        }

        return [
            'state' => $state,
            'a' => ['status' => $aStatus, 'outcome' => $aOutcome, 'message' => $aMessage],
            'b' => ['status' => $bStatus, 'outcome' => $bOutcome, 'message' => $bMessage],
            'failed' => $failed,
            'checked' => true,
        ];
    }

    /**
     * Run both fixed-path probes in parallel (cURL multi) or sequentially
     * (streams) when cURL is unavailable.
     *
     * @param callable(string): (array{status: int, body: string}|null)|null $fetch test seam
     * @return array{
     *   state: string,
     *   a: array{status: int|null, outcome: string, message: string},
     *   b: array{status: int|null, outcome: string, message: string},
     *   failed: list<string>,
     *   checked: bool
     * }
     */
    public static function run(string $siteUrl, ?callable $fetch = null): array
    {
        $base = rtrim($siteUrl, '/');
        $urlA = $base . self::PATH_HEALTH;
        $urlB = $base . self::PATH_TEMPLATE;

        if ($fetch !== null) {
            $resA = $fetch($urlA);
            $resB = $fetch($urlB);
            return self::check(self::statusOf($resA), self::bodyOf($resA), self::statusOf($resB));
        }

        [$resA, $resB] = self::fetchBoth($urlA, $urlB);
        return self::check(self::statusOf($resA), self::bodyOf($resA), self::statusOf($resB));
    }

    /**
     * @return array{
     *   state: string, a: array{status: int|null, outcome: string, message: string},
     *   b: array{status: int|null, outcome: string, message: string},
     *   failed: list<string>, checked: bool
     * }
     */
    public static function skipped(): array
    {
        $result = self::check(null, null, null);
        $result['state'] = self::STATE_SKIP;
        $result['a']['message'] = 'Apache / LiteSpeed 会读取 .htaccess，无需额外探测';
        $result['b']['message'] = 'Apache / LiteSpeed 会读取 .htaccess，无需额外探测';
        $result['failed'] = [];
        $result['checked'] = false;
        return $result;
    }

    /**
     * @param mixed $res
     */
    private static function statusOf(mixed $res): ?int
    {
        if (!is_array($res) || !isset($res['status'])) {
            return null;
        }
        $status = (int) $res['status'];
        return $status > 0 ? $status : null;
    }

    /**
     * @param mixed $res
     */
    private static function bodyOf(mixed $res): ?string
    {
        if (!is_array($res) || !array_key_exists('body', $res)) {
            return null;
        }
        return (string) $res['body'];
    }

    /**
     * @return array{0: array{status: int, body: string}|null, 1: array{status: int, body: string}|null}
     */
    private static function fetchBoth(string $urlA, string $urlB): array
    {
        if (function_exists('curl_multi_init') && function_exists('curl_init')) {
            return self::fetchWithCurlMulti($urlA, $urlB);
        }
        if (filter_var((string) ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            return [self::fetchWithStream($urlA), self::fetchWithStream($urlB)];
        }
        return [null, null];
    }

    /**
     * @return array{0: array{status: int, body: string}|null, 1: array{status: int, body: string}|null}
     */
    private static function fetchWithCurlMulti(string $urlA, string $urlB): array
    {
        $mh = curl_multi_init();
        if ($mh === false) {
            return [null, null];
        }
        $handles = [];
        foreach ([$urlA, $urlB] as $url) {
            $ch = curl_init($url);
            if ($ch === false) {
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'memos-install-probe/1.0',
                CURLOPT_HTTPHEADER => ['Accept: */*', 'Cache-Control: no-cache'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[] = $ch;
        }
        if ($handles === []) {
            curl_multi_close($mh);
            return [null, null];
        }
        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running > 0) {
                curl_multi_select($mh, 0.25);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $ch) {
            $body = curl_multi_getcontent($ch);
            $info = curl_getinfo($ch);
            $errno = curl_errno($ch);
            if ($errno === 0 && is_string($body)) {
                $code = (int) ($info['http_code'] ?? 0);
                $results[] = $code > 0 ? ['status' => $code, 'body' => $body] : null;
            } else {
                $results[] = null;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        while (count($results) < 2) {
            $results[] = null;
        }
        return [$results[0], $results[1]];
    }

    /**
     * @return array{status: int, body: string}|null
     */
    private static function fetchWithStream(string $url): ?array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => "User-Agent: memos-install-probe/1.0\r\nAccept: */*\r\nConnection: close\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return null;
        }
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        $status = 0;
        foreach ((array) $headers as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status === 0) {
            return null;
        }
        return ['status' => $status, 'body' => (string) $body];
    }
}
