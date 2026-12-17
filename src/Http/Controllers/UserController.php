<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Repository\MemoRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Support\Config;
use App\Support\DateGroup;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

final class UserController extends BaseController
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        Config $config,
        Settings $settings,
        AuthService $auth,
        private UserRepository $users,
        private MemoRepository $memos
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $username = rawurldecode((string) $args['username']);
        $profile = $this->users->findByUsername($username);
        if ($profile === null) {
            throw new HttpNotFoundException($request, '用户不存在');
        }
        $viewerId = $this->userId($request);
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));

        $total = $this->memos->countByUser((int) $profile['id'], $viewerId);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $items = $this->memos->byUser((int) $profile['id'], $viewerId, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        $pinned = [];
        $regular = [];
        foreach ($items as $memo) {
            if ($page === 1 && (int) $memo['pinned'] === 1) {
                $pinned[] = $memo;
            } else {
                $regular[] = $memo;
            }
        }
        $tz = (string) $request->getAttribute('timezone');
        $groups = DateGroup::group($regular, $tz);
        $base = '/u/' . rawurlencode((string) $profile['username']);
        $pagination = $this->pagination($page, self::PER_PAGE, $total, static function (int $p) use ($base): string {
            return $p > 1 ? $base . '?page=' . $p : $base;
        });

        return $this->view->render($request, $response, 'user_profile.html.twig', [
            'profile' => [
                'id' => (int) $profile['id'],
                'username' => (string) $profile['username'],
                'display_name' => (string) $profile['display_name'],
                'role' => (string) $profile['role'],
                'title_id' => isset($profile['title_id']) && $profile['title_id'] !== null ? (int) $profile['title_id'] : null,
                'title_name' => isset($profile['title_name']) && $profile['title_name'] !== null ? (string) $profile['title_name'] : null,
                'title_color' => isset($profile['title_color']) && $profile['title_color'] !== null ? (string) $profile['title_color'] : null,
                'created_at' => (string) $profile['created_at'],
            ],
            'pinned_memos' => $pinned,
            'groups' => $groups,
            'pagination' => $pagination,
        ]);
    }
}
