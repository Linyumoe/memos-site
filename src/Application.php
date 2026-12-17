<?php

declare(strict_types=1);

namespace App;

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MemoController;
use App\Http\Controllers\OwnerRecoverController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Http\Middleware\ForcePasswordChangeMiddleware;
use App\Http\Middleware\FlashMiddleware;
use App\Http\Middleware\RequireLoginMiddleware;
use App\Http\Middleware\RequireOwnerMiddleware;
use App\Repository\MemoRepository;
use App\Repository\SessionRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Support\Config;
use App\Support\Database;
use App\Support\Migrator;
use App\Support\RateLimiter;
use App\Support\Settings;
use App\View\AppTwigExtension;
use App\View\ErrorPage;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpSpecializedException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Throwable;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class Application
{
    /**
     * Installed = data/config.php is valid AND the database contains an owner.
     * Anything else routes to the /install wizard.
     *
     * @return array{installed: bool, config: Config|null}
     */
    public static function detectInstallation(string $basePath): array
    {
        $config = Config::load($basePath);
        if ($config === null) {
            return ['installed' => false, 'config' => null];
        }
        if (!is_file($config->dbPath())) {
            return ['installed' => false, 'config' => $config];
        }
        try {
            $pdo = Database::connect($config->dbPath());
            $owners = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'owner'")->fetchColumn();
            return ['installed' => $owners > 0, 'config' => $config];
        } catch (Throwable) {
            return ['installed' => false, 'config' => $config];
        }
    }

    /**
     * @return array{0: \Slim\App, 1: Config}
     */
    public static function boot(string $basePath, Config $config): array
    {
        date_default_timezone_set('UTC');

        $pdo = Database::connect($config->dbPath());
        (new Migrator($pdo))->migrate();

        $settings = new Settings($pdo);
        $rateLimiter = new RateLimiter($pdo);
        $users = new UserRepository($pdo);
        $sessions = new SessionRepository($pdo);
        $memos = new MemoRepository($pdo);
        $auth = new AuthService($pdo, $config, $settings, $users, $sessions);

        $twig = self::createTwig($config);
        $view = new View($twig, $settings, $config);

        $responseFactory = new ResponseFactory();
        AppFactory::setResponseFactory($responseFactory);
        $app = AppFactory::create();

        // Added first => innermost. Execution order is the reverse of this list:
        // Error -> BodyParsing -> CSRF -> Flash -> Auth -> ForcePasswordChange -> Routing -> Route.
        $app->addRoutingMiddleware();
        $app->add(new ForcePasswordChangeMiddleware($responseFactory));
        $app->add(new AuthMiddleware($auth, $config));
        $app->add(new FlashMiddleware($config));
        $app->add(new CsrfMiddleware($config));
        $app->addBodyParsingMiddleware();
        $errorMiddleware = $app->addErrorMiddleware(false, false, false);

        $errorMiddleware->setDefaultErrorHandler(
            static function (ServerRequestInterface $request, Throwable $exception, bool $displayErrorDetails) use ($app, $view, $config): ResponseInterface {
                $status = 500;
                if ($exception instanceof HttpSpecializedException) {
                    $code = (int) $exception->getCode();
                    if ($code >= 400 && $code <= 599) {
                        $status = $code;
                    }
                }
                if ($status >= 500) {
                    self::logError($config, $exception, $request);
                }
                $response = $app->getResponseFactory()->createResponse($status);
                $response->getBody()->write(ErrorPage::render($view->twig(), $status));
                return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
            }
        );

        $home = new HomeController($view, $config, $settings, $auth, $memos);
        $authController = new AuthController($view, $config, $settings, $auth, $rateLimiter);
        $account = new AccountController($view, $config, $settings, $auth);
        $memoController = new MemoController($view, $config, $settings, $auth, $memos, $rateLimiter);
        $userController = new UserController($view, $config, $settings, $auth, $users, $memos);
        $searchController = new SearchController($view, $config, $settings, $auth, $memos);
        $adminController = new AdminController($view, $config, $settings, $auth);
        $ownerRecover = new OwnerRecoverController($view, $config, $settings, $auth, $rateLimiter);

        $requireLogin = new RequireLoginMiddleware($responseFactory);
        $requireOwner = new RequireOwnerMiddleware($responseFactory);

        $app->get('/', [$home, 'index']);
        $app->get('/m/{id:[0-9]+}', [$memoController, 'show']);
        $app->get('/u/{username}', [$userController, 'show']);
        $app->get('/search', [$searchController, 'index']);

        $app->get('/register', [$authController, 'showRegister']);
        $app->post('/register', [$authController, 'register']);
        $app->get('/login', [$authController, 'showLogin']);
        $app->post('/login', [$authController, 'login']);
        $app->post('/logout', [$authController, 'logout']);

        $app->get('/account', [$account, 'index'])->add($requireLogin);
        $app->post('/account', [$account, 'updateProfile'])->add($requireLogin);
        $app->get('/account/password', [$account, 'passwordForm'])->add($requireLogin);
        $app->post('/account/password', [$account, 'changePassword'])->add($requireLogin);

        $app->get('/memos/new', [$memoController, 'createForm'])->add($requireLogin);
        $app->post('/memos', [$memoController, 'store'])->add($requireLogin);
        $app->post('/preview', [$memoController, 'preview'])->add($requireLogin);
        $app->get('/memos/{id:[0-9]+}/edit', [$memoController, 'editForm'])->add($requireLogin);
        $app->post('/memos/{id:[0-9]+}/pin', [$memoController, 'togglePin'])->add($requireLogin);
        $app->post('/memos/{id:[0-9]+}/delete', [$memoController, 'destroy'])->add($requireLogin);
        $app->post('/memos/{id:[0-9]+}', [$memoController, 'update'])->add($requireLogin);

        $app->get('/admin', [$adminController, 'index'])->add($requireOwner);

        $app->get('/owner/recover', [$ownerRecover, 'form']);
        $app->post('/owner/recover', [$ownerRecover, 'submit']);

        // Once installed, /install and its POST are permanently gone (404).
        $installGone = static function (ServerRequestInterface $request, ResponseInterface $response) use ($view): ResponseInterface {
            $response = $response->withStatus(404);
            $response->getBody()->write(ErrorPage::render($view->twig(), 404));
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        };
        $app->map(['GET', 'POST'], '/install', $installGone);
        $app->map(['GET', 'POST'], '/install/', $installGone);
        $app->map(['GET', 'POST'], '/install.php', $installGone);

        // Fixed marker used by the installer's route probe (also handled for the
        // uninstalled state in Kernel/InstallHandler).
        $app->get('/__health', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $response->getBody()->write(\App\Support\InstallationProbe::HEALTH_MARKER);
            return $response->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
        });

        return [$app, $config];
    }

    private static function createTwig(Config $config): Environment
    {
        $loader = new FilesystemLoader($config->basePath() . '/templates');
        $options = [
            'autoescape' => 'html',
            'strict_variables' => false,
            'charset' => 'UTF-8',
            'cache' => false,
        ];
        if ($config->isProduction()) {
            $cacheDir = $config->dataDir() . '/twig_cache';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            if (is_dir($cacheDir) && is_writable($cacheDir)) {
                $options['cache'] = $cacheDir;
            }
        }
        $twig = new Environment($loader, $options);
        $twig->addExtension(new AppTwigExtension());
        return $twig;
    }

    private static function logError(Config $config, Throwable $exception, ServerRequestInterface $request): void
    {
        $line = sprintf(
            "[%s] %s %s | %s: %s in %s:%d\n%s\n",
            gmdate('c'),
            $request->getMethod(),
            $request->getUri()->getPath(),
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString()
        );
        @file_put_contents($config->logFile(), $line, FILE_APPEND | LOCK_EX);
    }
}
