<?php
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../support/RateLimiter.php';

class Comment
{
    /** Search non-banned comments, optionally excluding blocked accounts, with pagination. */
    public static function search(
        string $query,
        ?int $viewerId = null,
        int $limit = 12,
        int $offset = 0
    ): array
    {
        if ($limit < 1 || $limit > 50 || $offset < 0) {
            throw new InvalidArgumentException('Comment search pagination is out of range.');
        }

        $pdo = Database::connect();
        $searchTerm = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $sql = 'SELECT comments.id, comments.post_id, comments.content, comments.created_at,
                       comments.title, comments.post_username,
                       comments.user_id, comments.username, comments.avatar
                FROM comment_feed AS comments
                WHERE comments.content LIKE ? ESCAPE \'!\'';
        $params = [$searchTerm];

        if ($viewerId !== null) {
            $sql .= '
                AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id IN (comments.post_user_id, comments.user_id))
                       OR (blocks.blocked_id = ? AND blocks.blocker_id IN (comments.post_user_id, comments.user_id))
                )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $sql .= ' ORDER BY comments.created_at DESC, comments.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Count non-banned comments matching a query, optionally excluding blocked accounts. */
    public static function countSearchResults(string $query, ?int $viewerId = null): int
    {
        $pdo = Database::connect();
        $searchTerm = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $sql = 'SELECT COUNT(*)
                FROM comment_feed AS comments
                WHERE comments.content LIKE ? ESCAPE \'!\'';
        $params = [$searchTerm];

        if ($viewerId !== null) {
            $sql .= '
                AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id IN (comments.post_user_id, comments.user_id))
                       OR (blocks.blocked_id = ? AND blocks.blocker_id IN (comments.post_user_id, comments.user_id))
                )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** Trim and validate the content of a comment. */
    private static function validateContent(string $content): string
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('Write a comment before posting.');
        }
        if (mb_strlen($content, 'UTF-8') > 500) {
            throw new InvalidArgumentException('Comments must be 500 characters or fewer.');
        }
        return $content;
    }

    /** Create a comment after enforcing the user's comment rate limit. */
    public static function create(int $postId, int $userId, string $content): int
    {
        $content = self::validateContent($content);
        $retryAfter = RateLimiter::consume('comment', 'user:' . $userId, 10, 600);
        if ($retryAfter > 0) {
            throw new RateLimitException(
                $retryAfter,
                'You have posted several comments recently. Try again in ' . RateLimiter::formatWait($retryAfter) . '.'
            );
        }

        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'INSERT INTO comments (post_id, user_id, content) VALUES (?, ?, ?)'
        );
        $stmt->execute([$postId, $userId, $content]);
        return (int) $pdo->lastInsertId();
    }

    /** Update a comment only when it belongs to the given user and post. */
    public static function updateOwned(int $commentId, int $postId, int $userId, string $content): bool
    {
        $content = self::validateContent($content);

        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'UPDATE comments SET content = ?
             WHERE id = ? AND post_id = ? AND user_id = ?'
        );
        $stmt->execute([$content, $commentId, $postId, $userId]);
        if ($stmt->rowCount() === 1) {
            return true;
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM comments
             WHERE id = ? AND post_id = ? AND user_id = ?'
        );
        $stmt->execute([$commentId, $postId, $userId]);
        return $stmt->fetchColumn() !== false;
    }

    /** List non-banned comments on a post in chronological order. */
    public static function findByPost(int $postId): array
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT id, user_id, content, created_at, username, avatar
             FROM comment_feed
             WHERE post_id = ?
             ORDER BY created_at ASC, id ASC'
        );
        $stmt->execute([$postId]);
        return $stmt->fetchAll();
    }

    /** Return newest non-banned comments, optionally excluding blocked accounts for a viewer. */
    public static function findLatest(?int $viewerId = null, int $limit = 6): array
    {
        if ($limit < 1 || $limit > 50) {
            throw new InvalidArgumentException('Latest comment limit is out of range.');
        }

        $pdo = Database::connect();
        $sql = 'SELECT comments.id, comments.post_id, comments.content, comments.created_at,
                       comments.title, comments.user_id, comments.username, comments.avatar
                FROM comment_feed AS comments';
        $params = [];

        if ($viewerId !== null) {
            $sql .= '
                WHERE NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id IN (comments.post_user_id, comments.user_id))
                       OR (blocks.blocked_id = ? AND blocks.blocker_id IN (comments.post_user_id, comments.user_id))
                )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $sql .= ' ORDER BY comments.created_at DESC, comments.id DESC LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Delete a comment only when it belongs to the given user and post. */
    public static function deleteOwned(int $commentId, int $postId, int $userId): bool
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'DELETE FROM comments
             WHERE id = ? AND post_id = ? AND user_id = ?'
        );
        $stmt->execute([$commentId, $postId, $userId]);
        return $stmt->rowCount() === 1;
    }

    /** Delete a comment from a post for a moderator workflow. */
    public static function deleteByModerator(int $commentId, int $postId): bool
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'DELETE FROM comments WHERE id = ? AND post_id = ?'
        );
        $stmt->execute([$commentId, $postId]);
        return $stmt->rowCount() === 1;
    }
}
