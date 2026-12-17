<?php

declare(strict_types=1);

namespace App\Repository;

use App\Domain\MemoVisibility;
use PDO;

final class MemoRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private const SELECT_COLUMNS = 'm.id, m.user_id, m.content, m.visibility, m.pinned, m.created_at, m.updated_at,
        u.username, u.display_name, u.role AS author_role, u.status AS author_status,
        u.title_id, t.name AS title_name, t.color AS title_color';

    /**
     * @return array<string, mixed>|null
     */
    public function findVisibleById(int $id, ?int $viewerId): ?array
    {
        [$scope, $scopeParams] = MemoVisibility::visibleTo($viewerId);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_COLUMNS . '
             FROM memos m JOIN users u ON u.id = m.user_id
             LEFT JOIN titles t ON t.id = u.title_id
             WHERE m.id = ? AND ' . $scope . '
             LIMIT 1'
        );
        $stmt->execute(array_merge([$id], $scopeParams));
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function timeline(?int $viewerId, ?string $tag, int $limit, int $offset): array
    {
        [$where, $params] = $this->where($viewerId, $tag);
        $sql = 'SELECT ' . self::SELECT_COLUMNS . '
                FROM memos m JOIN users u ON u.id = m.user_id
                LEFT JOIN titles t ON t.id = u.title_id
                WHERE ' . $where . '
                ORDER BY m.pinned DESC, m.created_at DESC, m.id DESC
                LIMIT ? OFFSET ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge($params, [$limit, $offset]));
        return $stmt->fetchAll();
    }

    public function countTimeline(?int $viewerId, ?string $tag): int
    {
        [$where, $params] = $this->where($viewerId, $tag);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM memos m JOIN users u ON u.id = m.user_id WHERE ' . $where
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function byUser(int $userId, ?int $viewerId, int $limit, int $offset): array
    {
        [$scope, $scopeParams] = MemoVisibility::visibleTo($viewerId);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_COLUMNS . '
             FROM memos m JOIN users u ON u.id = m.user_id
             LEFT JOIN titles t ON t.id = u.title_id
             WHERE m.user_id = ? AND ' . $scope . '
             ORDER BY m.pinned DESC, m.created_at DESC, m.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute(array_merge([$userId], $scopeParams, [$limit, $offset]));
        return $stmt->fetchAll();
    }

    public function countByUser(int $userId, ?int $viewerId): int
    {
        [$scope, $scopeParams] = MemoVisibility::visibleTo($viewerId);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM memos m JOIN users u ON u.id = m.user_id WHERE m.user_id = ? AND ' . $scope
        );
        $stmt->execute(array_merge([$userId], $scopeParams));
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(string $query, ?int $viewerId, ?string $tag, int $limit, int $offset): array
    {
        [$where, $params] = $this->searchWhere($query, $viewerId, $tag);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_COLUMNS . '
             FROM memos m JOIN users u ON u.id = m.user_id
             LEFT JOIN titles t ON t.id = u.title_id
             WHERE ' . $where . '
             ORDER BY m.pinned DESC, m.created_at DESC, m.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute(array_merge($params, [$limit, $offset]));
        return $stmt->fetchAll();
    }

    public function countSearch(string $query, ?int $viewerId, ?string $tag): int
    {
        [$where, $params] = $this->searchWhere($query, $viewerId, $tag);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM memos m JOIN users u ON u.id = m.user_id WHERE ' . $where
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function create(int $userId, string $content, string $visibility, string $now): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO memos (user_id, content, visibility, pinned, created_at, updated_at)
             VALUES (?, ?, ?, 0, ?, ?)'
        );
        $stmt->execute([$userId, $content, $visibility, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $content, string $visibility, string $now): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE memos SET content = ?, visibility = ?, updated_at = ? WHERE id = ?'
        );
        $stmt->execute([$content, $visibility, $now, $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM memos WHERE id = ?');
        $stmt->execute([$id]);
    }

    public function setPinned(int $id, bool $pinned, string $now): void
    {
        $stmt = $this->pdo->prepare('UPDATE memos SET pinned = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$pinned ? 1 : 0, $now, $id]);
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(?int $viewerId, ?string $tag): array
    {
        [$scope, $params] = MemoVisibility::visibleTo($viewerId);
        if ($tag !== null) {
            $scope .= ' AND has_tag(m.content, ?) = 1';
            $params[] = $tag;
        }
        return [$scope, $params];
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function searchWhere(string $query, ?int $viewerId, ?string $tag): array
    {
        [$where, $params] = $this->where($viewerId, $tag);
        if ($query !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
            $where .= " AND (m.content LIKE ? ESCAPE '\\' OR u.username LIKE ? ESCAPE '\\' OR u.display_name LIKE ? ESCAPE '\\')";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        return [$where, $params];
    }
}
