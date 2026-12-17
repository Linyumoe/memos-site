<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Repository\MemoRepository;
use App\Support\DateGroup;
use App\Support\Tags;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class HomeController extends BaseController
{
    private const PER_PAGE = 20;

    public function __construct(
        \App\View\View $view,
        \App\Support\Config $config,
        \App\Support\Settings $settings,
        \App\Service\AuthService $auth,
        private MemoRepository $memos
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $viewerId = $this->userId($request);
        $query = $request->getQueryParams();
        $tagRaw = $query['tag'] ?? null;
        $tag = is_string($tagRaw) ? Tags::normalizeFilter($tagRaw) : null;
        $page = max(1, (int) ($query['page'] ?? 1));

        $total = $this->memos->countTimeline($viewerId, $tag);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $items = $this->memos->timeline($viewerId, $tag, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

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

        $pagination = $this->pagination($page, self::PER_PAGE, $total, static function (int $p) use ($tag): string {
            $params = [];
            if ($tag !== null) {
                $params['tag'] = $tag;
            }
            if ($p > 1) {
                $params['page'] = $p;
            }
            return $params === [] ? '/' : '/?' . http_build_query($params);
        });

        return $this->view->render($request, $response, 'home.html.twig', [
            'pinned_memos' => $pinned,
            'groups' => $groups,
            'active_tag' => $tag,
            'pagination' => $pagination,
        ]);
    }
}
