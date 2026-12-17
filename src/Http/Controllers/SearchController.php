<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Repository\MemoRepository;
use App\Service\AuthService;
use App\Support\Config;
use App\Support\DateGroup;
use App\Support\Settings;
use App\Support\Tags;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SearchController extends BaseController
{
    private const PER_PAGE = 20;

    public function __construct(
        View $view,
        Config $config,
        Settings $settings,
        AuthService $auth,
        private MemoRepository $memos
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $viewerId = $this->userId($request);
        $query = $request->getQueryParams();
        $qRaw = $query['q'] ?? '';
        $q = is_string($qRaw) ? trim($qRaw) : '';
        if (mb_strlen($q, 'UTF-8') > 100) {
            $q = mb_substr($q, 0, 100, 'UTF-8');
        }
        $tagRaw = $query['tag'] ?? null;
        $tag = is_string($tagRaw) ? Tags::normalizeFilter($tagRaw) : null;
        $page = max(1, (int) ($query['page'] ?? 1));

        $hasQuery = $q !== '' || $tag !== null;
        $total = 0;
        $items = [];
        if ($hasQuery) {
            $total = $q === ''
                ? $this->memos->countTimeline($viewerId, $tag)
                : $this->memos->countSearch($q, $viewerId, $tag);
            $pages = max(1, (int) ceil($total / self::PER_PAGE));
            $page = min($page, $pages);
            $items = $q === ''
                ? $this->memos->timeline($viewerId, $tag, self::PER_PAGE, ($page - 1) * self::PER_PAGE)
                : $this->memos->search($q, $viewerId, $tag, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        }

        $tz = (string) $request->getAttribute('timezone');
        $groups = DateGroup::group($items, $tz);
        $pagination = $this->pagination($page, self::PER_PAGE, $total, static function (int $p) use ($q, $tag): string {
            $params = [];
            if ($q !== '') {
                $params['q'] = $q;
            }
            if ($tag !== null) {
                $params['tag'] = $tag;
            }
            if ($p > 1) {
                $params['page'] = $p;
            }
            return '/search?' . http_build_query($params);
        });

        return $this->view->render($request, $response, 'search.html.twig', [
            'q' => $q,
            'active_tag' => $tag,
            'has_query' => $hasQuery,
            'groups' => $groups,
            'pagination' => $pagination,
        ]);
    }
}
