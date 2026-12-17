<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\MemoVisibility;
use App\Repository\MemoRepository;
use App\Service\AuthService;
use App\Support\Clock;
use App\Support\Config;
use App\Support\Flash;
use App\Support\RateLimiter;
use App\Support\Settings;
use App\View\View;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

final class MemoController extends BaseController
{
    public function __construct(
        View $view,
        Config $config,
        Settings $settings,
        AuthService $auth,
        private MemoRepository $memos,
        private RateLimiter $rateLimiter
    ) {
        parent::__construct($view, $config, $settings, $auth);
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $viewerId = $this->userId($request);
        $memo = $this->memos->findVisibleById((int) $args['id'], $viewerId);
        if ($memo === null) {
            throw new HttpNotFoundException($request, '笔记不存在');
        }
        return $this->view->render($request, $response, 'memo_show.html.twig', [
            'memo' => $memo,
        ]);
    }

    public function createForm(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->renderForm($request, $response, 'create', '', MemoVisibility::PUBLIC, null, 200, null, null);
    }

    public function store(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $post = $this->post($request);
        $content = trim((string) ($post['content'] ?? ''));
        $visibilityRaw = $post['visibility'] ?? MemoVisibility::PUBLIC;
        $visibility = is_string($visibilityRaw) ? $visibilityRaw : '';
        $error = $this->validateMemo($content, $visibility);
        if ($error !== null) {
            return $this->renderForm($request, $response, 'create', $content, $visibility, $error, 422, null, null);
        }

        $limit = $this->rateLimiter->hit('post:' . $user['id'], 20, 3600);
        if (!$limit['allowed']) {
            return $this->renderForm(
                $request,
                $response,
                'create',
                $content,
                $visibility,
                '发布过于频繁，请稍后再试（每小时最多 20 条）',
                429,
                $limit['retry_after'],
                null
            );
        }

        $id = $this->memos->create((int) $user['id'], $content, $visibility, Clock::now());
        $target = $this->safeNext($post['redirect_to'] ?? null, '/m/' . $id);
        $response = Flash::attach($response, 'success', '已发布', $this->config);
        return $this->redirect($response, $target);
    }

    public function editForm(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $memo = $this->findVisibleOr404($request, (int) $args['id']);
        if ((int) $memo['user_id'] !== (int) $user['id']) {
            throw new HttpForbiddenException($request, '只能编辑自己的笔记');
        }
        return $this->renderForm(
            $request,
            $response,
            'edit',
            (string) $memo['content'],
            (string) $memo['visibility'],
            null,
            200,
            null,
            (int) $memo['id']
        );
    }

    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $memo = $this->findVisibleOr404($request, (int) $args['id']);
        if ((int) $memo['user_id'] !== (int) $user['id']) {
            throw new HttpForbiddenException($request, '只能编辑自己的笔记');
        }
        $post = $this->post($request);
        $content = trim((string) ($post['content'] ?? ''));
        $visibilityRaw = $post['visibility'] ?? MemoVisibility::PUBLIC;
        $visibility = is_string($visibilityRaw) ? $visibilityRaw : '';
        $error = $this->validateMemo($content, $visibility);
        if ($error !== null) {
            return $this->renderForm($request, $response, 'edit', $content, $visibility, $error, 422, null, (int) $memo['id']);
        }
        $this->memos->update((int) $memo['id'], $content, $visibility, Clock::now());
        $target = $this->safeNext($post['redirect_to'] ?? null, '/m/' . (int) $memo['id']);
        $response = Flash::attach($response, 'success', '已保存', $this->config);
        return $this->redirect($response, $target);
    }

    public function togglePin(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $memo = $this->findVisibleOr404($request, (int) $args['id']);
        if ((int) $memo['user_id'] !== (int) $user['id']) {
            throw new HttpForbiddenException($request, '只能置顶自己的笔记');
        }
        $pinned = (int) $memo['pinned'] === 1;
        $this->memos->setPinned((int) $memo['id'], !$pinned, Clock::now());
        $post = $this->post($request);
        $target = $this->safeNext($post['return'] ?? null, '/m/' . (int) $memo['id']);
        $response = Flash::attach($response, 'success', $pinned ? '已取消置顶' : '已置顶', $this->config);
        return $this->redirect($response, $target);
    }

    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            return $this->redirect($response, '/login');
        }
        $memo = $this->findVisibleOr404($request, (int) $args['id']);
        $isAuthor = (int) $memo['user_id'] === (int) $user['id'];
        $isOwner = ($user['role'] ?? '') === 'owner';
        // Owner can delete other users' notes only inside their visible range
        // (others' private notes are already 404 above and can never be deleted).
        if (!$isAuthor && !$isOwner) {
            throw new HttpForbiddenException($request, '只能删除自己的笔记');
        }
        $this->memos->delete((int) $memo['id']);
        $post = $this->post($request);
        $target = $this->safeNext($post['return'] ?? null, '/');
        if (str_starts_with($target, '/m/')) {
            $target = '/';
        }
        $response = Flash::attach($response, 'success', '已删除', $this->config);
        return $this->redirect($response, $target);
    }

    /**
     * Renders the editor's "预览" tab through the exact same content filter as
     * published notes (escape + tag markup), returned as JSON for the client.
     */
    public function preview(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->user($request);
        if ($user === null) {
            $response->getBody()->write(json_encode(['error' => '请先登录'], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json; charset=utf-8');
        }
        $post = $this->post($request);
        $content = (string) ($post['content'] ?? '');
        if (mb_strlen($content, 'UTF-8') > 10000) {
            $content = mb_substr($content, 0, 10000, 'UTF-8');
        }
        $html = $this->view->twig()->createTemplate('{{ content|content }}')->render(['content' => $content]);
        $response->getBody()->write(json_encode(['html' => $html], JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @return array<string, mixed>
     */
    private function findVisibleOr404(ServerRequestInterface $request, int $id): array
    {
        $memo = $this->memos->findVisibleById($id, $this->userId($request));
        if ($memo === null) {
            throw new HttpNotFoundException($request, '笔记不存在');
        }
        return $memo;
    }

    private function validateMemo(string $content, string $visibility): ?string
    {
        if ($content === '') {
            return '正文不能为空';
        }
        if (mb_strlen($content, 'UTF-8') > 10000) {
            return '正文不能超过 10,000 个字符';
        }
        if (!MemoVisibility::isValid($visibility)) {
            return '可见性选项无效';
        }
        return null;
    }

    private function renderForm(
        ServerRequestInterface $request,
        ResponseInterface $response,
        string $mode,
        string $content,
        string $visibility,
        ?string $error,
        int $status,
        ?int $retryAfter,
        ?int $memoId
    ): ResponseInterface {
        $response = $response->withStatus($status);
        if ($retryAfter !== null) {
            $response = $response->withHeader('Retry-After', (string) $retryAfter);
        }
        return $this->view->render($request, $response, 'memo_form.html.twig', [
            'mode' => $mode,
            'memo_id' => $memoId,
            'content' => $content,
            'visibility' => $visibility,
            'error' => $error,
            'form_action' => $mode === 'edit' ? '/memos/' . (int) $memoId : '/memos',
            'cancel_url' => $mode === 'edit' ? '/m/' . (int) $memoId : '/',
        ]);
    }
}
