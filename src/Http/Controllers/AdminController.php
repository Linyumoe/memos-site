<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Service\AuthService;
use App\Support\Config;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AdminController extends BaseController
{
    public function __construct(View $view, Config $config, Settings $settings, AuthService $auth)
    {
        parent::__construct($view, $config, $settings, $auth);
    }

    /**
     * M1 placeholder. Site settings, member management, storage settings and the
     * ZIP export are delivered in M3 (SPEC §3.8 / M3).
     */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->view->render($request, $response, 'admin/index.html.twig', []);
    }
}
