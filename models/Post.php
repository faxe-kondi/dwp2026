<?php
require_once __DIR__ . '/../db.php';

class Post
{
    /** Set or clear a post pin, optionally requiring ownership of the post. */
    private static function setPin(int $id, string $column, bool $pinned, ?int $ownerId = null): bool
    {
        if (!in_array($column, ['front_pinned_at', 'profile_pinned_at'], true)) {
            throw new InvalidArgumentException('Choose a valid post pin.');
        }

        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $sql = 'SELECT id FROM posts WHERE id = ?';
            $params = [$id];
            if ($ownerId !== null) {
                $sql .= ' AND user_id = ?';
                $params[] = $ownerId;
            }
            $stmt = $pdo->prepare($sql . ' FOR UPDATE');
            $stmt->execute($params);
            if (!$stmt->fetch()) {
                $pdo->rollBack();
                return false;
            }

            $stmt = $pdo->prepare(
                'UPDATE posts
                 SET ' . $column . ' = CASE WHEN ? THEN COALESCE(' . $column . ', CURRENT_TIMESTAMP) ELSE NULL END
                 WHERE id = ?'
            );
            $stmt->execute([$pinned, $id]);
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Set or clear the homepage pin on a post. */
    public static function setFrontPinned(int $id, bool $pinned): bool
    {
        return self::setPin($id, 'front_pinned_at', $pinned);
    }

    /** Set or clear a profile pin on a post owned by the given user. */
    public static function setProfilePinnedOwned(int $id, int $userId, bool $pinned): bool
    {
        return self::setPin($id, 'profile_pinned_at', $pinned, $userId);
    }

    /** Insert a post and return its database ID. */
    public static function create(int $userId, string $filename, string $title, ?string $caption): int
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare('INSERT INTO posts (user_id, filename, title, caption) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $filename, $title, $caption]);
        return (int) $pdo->lastInsertId();
    }


    /** Find a non-banned post with engagement counts and the viewer's like state. */
    public static function findById(int $id, ?int $viewerId = null): ?array
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT posts.id, posts.user_id, posts.filename, posts.title, posts.caption, posts.created_at,
                    posts.front_pinned_at, posts.profile_pinned_at,
                    users.username, users.avatar,
                    engagement.like_count AS likes,
                    engagement.comment_count AS comment_count,
                    EXISTS (
                        SELECT 1 FROM likes
                        WHERE likes.post_id = posts.id AND likes.user_id = ?
                    ) AS liked_by_viewer
             FROM posts
             JOIN users ON users.id = posts.user_id
             JOIN post_engagement AS engagement ON engagement.post_id = posts.id
             WHERE posts.id = ?
               AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)
             LIMIT 1'
        );
        $stmt->execute([$viewerId ?? 0, $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** List visible posts belonging to one user. */
    public static function findByUser(int $userId): array
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT posts.id, posts.user_id, posts.filename, posts.title, posts.caption, posts.created_at,
                    posts.front_pinned_at, posts.profile_pinned_at,
                    users.username, users.avatar,
                    engagement.like_count AS likes,
                    engagement.comment_count AS comment_count,
                    0 AS liked_by_viewer
             FROM posts
             JOIN users ON users.id = posts.user_id
             JOIN post_engagement AS engagement ON engagement.post_id = posts.id
             WHERE posts.user_id = ?
               AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)
             ORDER BY (posts.profile_pinned_at IS NULL) ASC, posts.profile_pinned_at DESC, posts.created_at DESC'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /** Search visible posts and return a bounded page of matching results. */
    public static function search(
        string $query,
        ?int $viewerId = null,
        int $limit = 12,
        int $offset = 0
    ): array
    {
        if ($limit < 1 || $limit > 50 || $offset < 0) {
            throw new InvalidArgumentException('Post search pagination is out of range.');
        }

        $pdo = Database::connect();
        $searchTerm = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $sql = 'SELECT posts.id, posts.user_id, posts.filename, posts.title, posts.caption, posts.created_at,
                       posts.front_pinned_at, posts.profile_pinned_at,
                       users.username, users.avatar,
                       engagement.like_count AS likes,
                       engagement.comment_count AS comment_count,
                       EXISTS (
                           SELECT 1 FROM likes
                           WHERE likes.post_id = posts.id AND likes.user_id = ?
                       ) AS liked_by_viewer
                FROM posts
                JOIN users ON users.id = posts.user_id
                JOIN post_engagement AS engagement ON engagement.post_id = posts.id
                WHERE (posts.title LIKE ? ESCAPE \'!\' OR posts.caption LIKE ? ESCAPE \'!\')
                  AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = users.id)';
        $params = [$viewerId ?? 0, $searchTerm, $searchTerm];

        if ($viewerId !== null) {
            $sql .= '
                AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id = posts.user_id)
                       OR (blocks.blocker_id = posts.user_id AND blocks.blocked_id = ?)
                )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $sql .= ' ORDER BY posts.created_at DESC, posts.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Count visible posts matching a search query. */
    public static function countSearchResults(string $query, ?int $viewerId = null): int
    {
        $pdo = Database::connect();
        $searchTerm = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $sql = 'SELECT COUNT(*)
                FROM posts
                JOIN users ON users.id = posts.user_id
                WHERE (posts.title LIKE ? ESCAPE \'!\' OR posts.caption LIKE ? ESCAPE \'!\')
                  AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = users.id)';
        $params = [$searchTerm, $searchTerm];

        if ($viewerId !== null) {
            $sql .= '
                AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id = posts.user_id)
                       OR (blocks.blocker_id = posts.user_id AND blocks.blocked_id = ?)
                )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** List posts liked by a user, excluding blocked or banned authors. */
    public static function findLikedByUser(int $userId): array
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT posts.id, posts.user_id, posts.filename, posts.title, posts.caption, posts.created_at,
                    posts.front_pinned_at, posts.profile_pinned_at,
                    users.username, users.avatar,
                    engagement.like_count AS likes,
                    engagement.comment_count AS comment_count,
                    1 AS liked_by_viewer
             FROM likes
             JOIN posts ON posts.id = likes.post_id
             JOIN users ON users.id = posts.user_id
             JOIN post_engagement AS engagement ON engagement.post_id = posts.id
             WHERE likes.user_id = ?
               AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)
               AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id = posts.user_id)
                       OR (blocks.blocker_id = posts.user_id AND blocks.blocked_id = ?)
               )
             ORDER BY likes.created_at DESC'
        );
        $stmt->execute([$userId, $userId, $userId]);
        return $stmt->fetchAll();
    }

    /** Rank posts by the likes they received in the last 48 hours. */
    public static function findHot(?int $viewerId = null): array
    {
        return self::findFeed(
            'JOIN (
                SELECT post_id, COUNT(*) AS hot_likes
                FROM likes
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
                GROUP BY post_id
             ) AS recent_likes ON recent_likes.post_id = posts.id
             ORDER BY recent_likes.hot_likes DESC, posts.created_at DESC',
            $viewerId,
            true
        );
    }

    /** Find the newest visible posts for the homepage feed. */
    public static function findNewest(?int $viewerId = null): array
    {
        return self::findFeed(
            'ORDER BY posts.created_at DESC',
            $viewerId
        );
    }

    /** Count non-banned posts, excluding authors blocked by either side when a viewer is supplied. */
    public static function countAll(?int $viewerId = null): int
    {
        $pdo = Database::connect();
        $sql = 'SELECT COUNT(*) FROM posts
                WHERE NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)';
        if ($viewerId !== null) {
            $sql .= '
                AND NOT EXISTS (
                    SELECT 1 FROM blocks
                    WHERE (blocks.blocker_id = ? AND blocks.blocked_id = posts.user_id)
                       OR (blocks.blocker_id = posts.user_id AND blocks.blocked_id = ?)
                )';
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$viewerId, $viewerId]);
            return (int) $stmt->fetchColumn();
        }

        return (int) $pdo->query($sql)->fetchColumn();
    }

    /** Return a sorted, paginated page of visible posts. */
    public static function findBrowsePage(
        int $limit,
        int $offset,
        ?int $viewerId = null,
        string $sort = 'newest',
        int $randomSeed = 1
    ): array
    {
        switch ($sort) {
            case 'likes':
                $orderBy = 'ORDER BY likes DESC, posts.created_at DESC, posts.id DESC';
                break;
            case 'comments':
                $orderBy = 'ORDER BY comment_count DESC, posts.created_at DESC, posts.id DESC';
                break;
            case 'random':
                if ($randomSeed < 1 || $randomSeed > 2147483647) {
                    throw new InvalidArgumentException('Random sort seed is out of range.');
                }
                $orderBy = 'ORDER BY RAND(' . $randomSeed . '), posts.id';
                break;
            case 'newest':
                $orderBy = 'ORDER BY posts.created_at DESC, posts.id DESC';
                break;
            default:
                throw new InvalidArgumentException('Unsupported browse sort order.');
        }

        return self::findFeed(
            $orderBy,
            $viewerId,
            false,
            $limit,
            $offset
        );
    }

    /** Find posts currently pinned to the homepage. */
    public static function findFrontPinned(?int $viewerId = null): array
    {
        return self::findFeed(
            'WHERE posts.front_pinned_at IS NOT NULL
             ORDER BY posts.front_pinned_at DESC, posts.created_at DESC',
            $viewerId,
            false,
            null
        );
    }

    /** Build a filtered post feed using the supplied ordering and joins. */
    private static function findFeed(
        string $feedSql,
        ?int $viewerId,
        bool $includeHotLikes = false,
        ?int $limit = 8,
        int $offset = 0
    ): array
    {
        if (($limit !== null && $limit < 1) || $offset < 0) {
            throw new InvalidArgumentException('Feed limits must be positive and offsets must be non-negative.');
        }

        $params = [$viewerId ?? 0];
        $filters = [
            'NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)',
        ];
        if ($viewerId !== null) {
            $filters[] = 'NOT EXISTS (
                SELECT 1 FROM blocks
                WHERE (blocks.blocker_id = ? AND blocks.blocked_id = posts.user_id)
                   OR (blocks.blocker_id = posts.user_id AND blocks.blocked_id = ?)
            )';
            $params[] = $viewerId;
            $params[] = $viewerId;
        }

        $orderPosition = stripos($feedSql, 'ORDER BY');
        if ($orderPosition === false) {
            throw new LogicException('Feed SQL must include an ORDER BY clause.');
        }
        $beforeOrder = substr($feedSql, 0, $orderPosition);
        $separator = preg_match('/^\s*WHERE\b/i', $beforeOrder) ? ' AND ' : ' WHERE ';
        $feedSql = $beforeOrder . $separator . implode(' AND ', $filters) . ' '
            . substr($feedSql, $orderPosition);

        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT posts.id, posts.user_id, posts.filename, posts.title, posts.caption, posts.created_at,
                    posts.front_pinned_at, posts.profile_pinned_at,
                    users.username, users.avatar,
                    ' . ($includeHotLikes ? 'recent_likes.hot_likes' : '0') . ' AS hot_likes,
                    engagement.like_count AS likes,
                    engagement.comment_count AS comment_count,
                    EXISTS (
                        SELECT 1 FROM likes
                        WHERE likes.post_id = posts.id AND likes.user_id = ?
                    ) AS liked_by_viewer
             FROM posts
             JOIN users ON users.id = posts.user_id
             JOIN post_engagement AS engagement ON engagement.post_id = posts.id
             ' . $feedSql
            . ($limit === null ? '' : ' LIMIT ' . $limit . ' OFFSET ' . $offset)
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** Update the title, caption, or image of a post owned by the user. */
    public static function updateOwned(
        int $id,
        int $userId,
        ?string $filename,
        string $title,
        ?string $caption
    ): bool
    {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT id FROM posts WHERE id = ? AND user_id = ? FOR UPDATE');
            $stmt->execute([$id, $userId]);
            if (!$stmt->fetch()) {
                $pdo->rollBack();
                return false;
            }

            $stmt = $pdo->prepare(
                'UPDATE posts SET filename = COALESCE(?, filename), title = ?, caption = ? WHERE id = ? AND user_id = ?'
            );
            $stmt->execute([$filename, $title, $caption, $id, $userId]);
            $pdo->commit();
            return true;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Delete a user's post and return its image filename when found. */
    public static function deleteOwned(int $id, int $userId): ?string
    {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT filename FROM posts WHERE id = ? AND user_id = ? FOR UPDATE');
            $stmt->execute([$id, $userId]);
            $filename = $stmt->fetchColumn();
            if ($filename === false) {
                $pdo->rollBack();
                return null;
            }

            $stmt = $pdo->prepare('DELETE FROM posts WHERE id = ? AND user_id = ?');
            $stmt->execute([$id, $userId]);
            $pdo->commit();
            return $filename;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Delete a post for a moderation workflow and return its image filename when found. */
    public static function deleteByModerator(int $id): ?string
    {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT filename FROM posts WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $filename = $stmt->fetchColumn();
            if ($filename === false) {
                $pdo->rollBack();
                return null;
            }

            $stmt = $pdo->prepare('DELETE FROM posts WHERE id = ?');
            $stmt->execute([$id]);
            $pdo->commit();
            return $filename;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Toggle a user's like on a post and return the updated like count. */
    public static function toggleLike(int $postId, int $userId): ?array
    {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT user_id FROM posts WHERE id = ? FOR UPDATE');
            $stmt->execute([$postId]);
            $ownerId = $stmt->fetchColumn();

            if ($ownerId === false) {
                $pdo->rollBack();
                return null;
            }
            if ((int) $ownerId === $userId) {
                $pdo->rollBack();
                throw new DomainException('You cannot like your own post.');
            }

            $stmt = $pdo->prepare('SELECT 1 FROM likes WHERE user_id = ? AND post_id = ?');
            $stmt->execute([$userId, $postId]);
            $liked = $stmt->fetchColumn() !== false;

            if ($liked) {
                $stmt = $pdo->prepare('DELETE FROM likes WHERE user_id = ? AND post_id = ?');
                $stmt->execute([$userId, $postId]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO likes (user_id, post_id) VALUES (?, ?)');
                $stmt->execute([$userId, $postId]);
            }

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM likes WHERE post_id = ?');
            $stmt->execute([$postId]);
            $likeCount = (int) $stmt->fetchColumn();
            $pdo->commit();

            return ['liked' => !$liked, 'likes' => $likeCount];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } catch (DomainException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}