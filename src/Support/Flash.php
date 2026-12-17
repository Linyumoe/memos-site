<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Flash
{
    /**
     * @return array{type: string, message: string}|null
     */
    public static function read(ServerRequestInterface $request, Config $config): ?array
    {
        $cookies = $request->getCookieParams();
        $raw = $cookies[Cookies::FLASH] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $data = SignedCookie::decode($raw, $config);
        if ($data === null) {
            return null;
        }
        $type = (string) ($data['type'] ?? 'info');
        $message = (string) ($data['message'] ?? '');
        if ($message === '' || !in_array($type, ['success', 'error', 'info'], true)) {
            return null;
        }
        return ['type' => $type, 'message' => mb_substr($message, 0, 300, 'UTF-8')];
    }

    public static function attach(ResponseInterface $response, string $type, string $message, Config $config): ResponseInterface
    {
        if (!in_array($type, ['success', 'error', 'info'], true)) {
            $type = 'info';
        }
        $message = mb_substr(trim($message), 0, 300, 'UTF-8');
        if ($message === '') {
            return $response;
        }
        $value = SignedCookie::encode(['type' => $type, 'message' => $message], $config);
        return Cookies::set($response, Cookies::FLASH, $value, time() + 120, $config, true);
    }
}
