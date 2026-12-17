<?php

declare(strict_types=1);

/**
 * Test helper that invokes the same service methods the M3 admin panel will use.
 * Usage: php tests/helpers/admin_action.php <reset-password|disable> <username>
 */
$basePath = dirname(__DIR__, 2);
require $basePath . '/vendor/autoload.php';

$config = \App\Support\Config::load($basePath);
if ($config === null) {
    echo json_encode(['ok' => false, 'error' => 'site not installed'], JSON_UNESCAPED_UNICODE) . "\n";
    exit(2);
}
$pdo = \App\Support\Database::connect($config->dbPath());
(new \App\Support\Migrator($pdo))->migrate();
$settings = new \App\Support\Settings($pdo);
$users = new \App\Repository\UserRepository($pdo);
$sessions = new \App\Repository\SessionRepository($pdo);
$auth = new \App\Service\AuthService($pdo, $config, $settings, $users, $sessions);

$action = (string) ($argv[1] ?? '');
$username = (string) ($argv[2] ?? '');
$user = $users->findByUsername($username);
if ($user === null) {
    echo json_encode(['ok' => false, 'error' => 'user not found'], JSON_UNESCAPED_UNICODE) . "\n";
    exit(2);
}

$result = match ($action) {
    'reset-password' => $auth->resetUserPassword((int) $user['id']),
    'disable' => $auth->setUserStatus((int) $user['id'], 'disabled'),
    default => ['ok' => false, 'error' => 'unknown action'],
};

echo json_encode($result, JSON_UNESCAPED_UNICODE) . "\n";
exit(($result['ok'] ?? false) ? 0 : 1);
