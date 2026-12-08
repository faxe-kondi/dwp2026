<?php
require_once __DIR__ . '/../db.php';

class ReportModeration
{
    private const MODERATION_CATEGORIES = [
        'users' => 'target_user_id',
        'posts' => 'target_post_id',
        'comments' => 'target_comment_id',
    ];

    /** Count report subjects that have reached the threshold since review. */
    public static function getUnreadSubjectCounts(int $userId, int $threshold = 3): array
    {
        $pdo = Database::connect();
        $counts = array_fill_keys(array_keys(self::MODERATION_CATEGORIES), 0);

        foreach (self::MODERATION_CATEGORIES as $category => $targetColumn) {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM (
                    SELECT reports.' . $targetColumn . '
                    FROM reports
                    LEFT JOIN moderation_report_checks AS checks
                      ON checks.user_id = ? AND checks.category = ?
                    WHERE reports.' . $targetColumn . ' IS NOT NULL
                    GROUP BY reports.' . $targetColumn . '
                    HAVING COUNT(reports.id) >= ?
                       AND (
                            MAX(checks.last_checked_at) IS NULL
                            OR SUM(
                                CASE WHEN reports.created_at <= checks.last_checked_at THEN 1 ELSE 0 END
                            ) < ?
                       )
                 ) AS unread_subjects'
            );
            $stmt->execute([$userId, $category, $threshold, $threshold]);
            $counts[$category] = (int) $stmt->fetchColumn();
        }

        return $counts;
    }

    /** Record when a moderator last reviewed a report category. */
    public static function markCategoryChecked(int $userId, string $category): void
    {
        if (!isset(self::MODERATION_CATEGORIES[$category])) {
            throw new InvalidArgumentException('Choose a valid report category.');
        }

        $stmt = Database::connect()->prepare(
            'INSERT INTO moderation_report_checks (user_id, category, last_checked_at)
             VALUES (?, ?, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE last_checked_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([$userId, $category]);
    }

    /** Return paginated subjects with at least the requested report threshold. */
    public static function getFlaggedSubjects(
        string $category,
        int $threshold = 3,
        int $limit = 12,
        int $offset = 0
    ): array {
        if (!isset(self::MODERATION_CATEGORIES[$category])) {
            throw new InvalidArgumentException('Choose a valid report category.');
        }
        if ($threshold < 1 || $limit < 1 || $limit > 50 || $offset < 0) {
            throw new InvalidArgumentException('Report pagination is out of range.');
        }

        $targetColumn = self::MODERATION_CATEGORIES[$category];
        $pdo = Database::connect();
        $countStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM (
                SELECT reports.' . $targetColumn . '
                FROM reports
                WHERE reports.' . $targetColumn . ' IS NOT NULL
                GROUP BY reports.' . $targetColumn . '
                HAVING COUNT(reports.id) >= ?
            ) AS flagged_subjects'
        );
        $countStmt->execute([$threshold]);
        $total = (int) $countStmt->fetchColumn();

        $selectSql = match ($category) {
            'users' => 'SELECT users.id, users.username, users.avatar, users.bio,
                               user_bans.user_id IS NOT NULL AS is_banned, roles.name AS role,
                               (SELECT COUNT(*) FROM posts
                                WHERE posts.user_id = users.id
                                  AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = posts.user_id)) AS posts,
                               (SELECT COUNT(*) FROM follows
                                WHERE follows.following_id = users.id
                                  AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = follows.follower_id)
                                  AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = follows.following_id)) AS followers,
                               COUNT(reports.id) AS report_count,
                               GROUP_CONCAT(DISTINCT report_reasons.name ORDER BY report_reasons.name SEPARATOR \', \') AS reasons,
                               MAX(reports.created_at) AS latest_report
                        FROM reports
                        JOIN report_reasons ON report_reasons.id = reports.reason_id
                        JOIN users ON users.id = reports.target_user_id
                        JOIN roles ON roles.id = users.role_id
                        LEFT JOIN user_bans ON user_bans.user_id = users.id
                        WHERE reports.target_user_id IS NOT NULL
                        GROUP BY users.id, users.username, user_bans.user_id, roles.name
                        HAVING COUNT(reports.id) >= ?
                        ORDER BY report_count DESC, latest_report DESC',
            'posts' => 'SELECT posts.id, posts.filename, posts.title, posts.caption, posts.created_at,
                               posts.front_pinned_at, posts.profile_pinned_at,
                               users.id AS user_id, users.username, users.avatar,
                               (SELECT COUNT(*) FROM likes WHERE likes.post_id = posts.id) AS likes,
                               (SELECT COUNT(*) FROM comments WHERE comments.post_id = posts.id) AS comment_count,
                               COUNT(reports.id) AS report_count,
                               GROUP_CONCAT(DISTINCT report_reasons.name ORDER BY report_reasons.name SEPARATOR \', \') AS reasons,
                               MAX(reports.created_at) AS latest_report
                        FROM reports
                        JOIN report_reasons ON report_reasons.id = reports.reason_id
                        JOIN posts ON posts.id = reports.target_post_id
                        JOIN users ON users.id = posts.user_id
                        WHERE reports.target_post_id IS NOT NULL
                        GROUP BY posts.id, posts.title, users.id, users.username
                        HAVING COUNT(reports.id) >= ?
                        ORDER BY report_count DESC, latest_report DESC',
            'comments' => 'SELECT comments.id, comments.content, posts.id AS post_id, posts.title AS post_title,
                                  users.id AS user_id, users.username,
                                  COUNT(reports.id) AS report_count,
                                  GROUP_CONCAT(DISTINCT report_reasons.name ORDER BY report_reasons.name SEPARATOR \', \') AS reasons,
                                  MAX(reports.created_at) AS latest_report
                           FROM reports
                           JOIN report_reasons ON report_reasons.id = reports.reason_id
                           JOIN comments ON comments.id = reports.target_comment_id
                           JOIN posts ON posts.id = comments.post_id
                           JOIN users ON users.id = comments.user_id
                           WHERE reports.target_comment_id IS NOT NULL
                           GROUP BY comments.id, comments.content, posts.id, posts.title, users.id, users.username
                           HAVING COUNT(reports.id) >= ?
                           ORDER BY report_count DESC, latest_report DESC',
        };

        $stmt = $pdo->prepare($selectSql . ' LIMIT ? OFFSET ?');
        $stmt->bindValue(1, $threshold, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(), 'total' => $total];
    }

    /** Load a reported subject and all reports filed against it. */
    public static function getSubjectReports(string $category, int $subjectId): array
    {
        if (!isset(self::MODERATION_CATEGORIES[$category]) || $subjectId < 1) {
            throw new InvalidArgumentException('Choose a valid reported subject.');
        }

        $targetColumn = self::MODERATION_CATEGORIES[$category];
        $pdo = Database::connect();
        $subjectSql = match ($category) {
            'users' => 'SELECT users.id, users.username, users.avatar, users.bio,
                               user_bans.user_id IS NOT NULL AS is_banned, roles.name AS role
                        FROM users
                        JOIN roles ON roles.id = users.role_id
                        LEFT JOIN user_bans ON user_bans.user_id = users.id
                        WHERE users.id = ?',
            'posts' => 'SELECT posts.id, posts.filename, posts.title, posts.caption, posts.created_at,
                               posts.front_pinned_at, posts.profile_pinned_at, users.id AS user_id,
                               users.username, users.avatar,
                               (SELECT COUNT(*) FROM likes WHERE likes.post_id = posts.id) AS likes,
                               (SELECT COUNT(*) FROM comments WHERE comments.post_id = posts.id) AS comment_count,
                               0 AS liked_by_viewer
                        FROM posts JOIN users ON users.id = posts.user_id WHERE posts.id = ?',
            'comments' => 'SELECT comments.id, comments.content, comments.post_id,
                                  posts.title AS post_title, users.id AS user_id, users.username, users.avatar
                           FROM comments
                           JOIN posts ON posts.id = comments.post_id
                           JOIN users ON users.id = comments.user_id
                           WHERE comments.id = ?',
        };
        $stmt = $pdo->prepare($subjectSql);
        $stmt->execute([$subjectId]);
        $subject = $stmt->fetch();
        if (!$subject) {
            throw new OutOfBoundsException('The reported subject could not be found.');
        }

        $stmt = $pdo->prepare(
            'SELECT reports.id, reports.details, reports.created_at,
                    report_reasons.name AS reason, reporters.username AS reporter_username
             FROM reports
             JOIN report_reasons ON report_reasons.id = reports.reason_id
             LEFT JOIN users AS reporters ON reporters.id = reports.reporter_id
             WHERE reports.' . $targetColumn . ' = ?
             ORDER BY
                CASE WHEN reports.details IS NOT NULL AND TRIM(reports.details) <> \'\' THEN 0 ELSE 1 END,
                reports.created_at DESC, reports.id DESC'
        );
        $stmt->execute([$subjectId]);

        return ['subject' => $subject, 'reports' => $stmt->fetchAll()];
    }

    /** Apply an authorized moderation action and clear resolved reports. */
    public static function moderateSubject(
        int $actorId,
        string $category,
        int $subjectId,
        string $action,
        string $reason = ''
    ): ?string {
        if (!isset(self::MODERATION_CATEGORIES[$category]) || $subjectId < 1) {
            throw new InvalidArgumentException('Choose a valid reported subject.');
        }

        $validActions = [
            'users' => ['dismiss', 'ban'],
            'posts' => ['dismiss', 'remove'],
            'comments' => ['dismiss', 'remove'],
        ];
        if (!in_array($action, $validActions[$category], true)) {
            throw new InvalidArgumentException('Choose a valid report action.');
        }
        if (mb_strlen($reason, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Ban reason must be 255 characters or fewer.');
        }

        $targetColumn = self::MODERATION_CATEGORIES[$category];
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'SELECT roles.name
                 FROM users
                 JOIN roles ON roles.id = users.role_id
                 WHERE users.id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$actorId]);
            $actorRole = $stmt->fetchColumn();
            if (!in_array($actorRole, ['owner', 'moderator'], true)) {
                throw new DomainException('You do not have permission to review reports.');
            }

            $filename = null;
            if ($category === 'users') {
                $stmt = $pdo->prepare(
                    'SELECT users.id, roles.name AS role
                     FROM users
                     JOIN roles ON roles.id = users.role_id
                     WHERE users.id = ?
                     FOR UPDATE'
                );
                $stmt->execute([$subjectId]);
                $subject = $stmt->fetch();
            } elseif ($category === 'posts') {
                $stmt = $pdo->prepare('SELECT id, filename FROM posts WHERE id = ? FOR UPDATE');
                $stmt->execute([$subjectId]);
                $subject = $stmt->fetch();
                $filename = $subject ? $subject['filename'] : null;
            } else {
                $stmt = $pdo->prepare('SELECT id FROM comments WHERE id = ? FOR UPDATE');
                $stmt->execute([$subjectId]);
                $subject = $stmt->fetch();
            }
            if (!$subject) {
                throw new OutOfBoundsException('The reported subject could not be found.');
            }

            if ($category === 'users' && $action === 'ban') {
                if (
                    $subjectId === $actorId
                    || $subject['role'] === 'owner'
                    || ($actorRole === 'moderator' && $subject['role'] !== 'user')
                ) {
                    throw new DomainException('You do not have permission to ban this account.');
                }
            }

            $stmt = $pdo->prepare(
                'SELECT reports.id
                 FROM reports
                 WHERE reports.' . $targetColumn . ' = ?
                 FOR UPDATE'
            );
            $stmt->execute([$subjectId]);
            if (!$stmt->fetchAll()) {
                throw new DomainException('This subject has no pending reports to resolve.');
            }

            if ($category === 'users' && $action === 'ban') {
                $stmt = $pdo->prepare(
                    'INSERT INTO user_bans (user_id, reason)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE reason = COALESCE(VALUES(reason), reason)'
                );
                $stmt->execute([$subjectId, $reason !== '' ? $reason : null]);
            }

            $stmt = $pdo->prepare(
                'DELETE FROM reports WHERE ' . $targetColumn . ' = ?'
            );
            $stmt->execute([$subjectId]);

            if ($category === 'posts' && $action === 'remove') {
                $stmt = $pdo->prepare('DELETE FROM posts WHERE id = ?');
                $stmt->execute([$subjectId]);
            } elseif ($category === 'comments' && $action === 'remove') {
                $stmt = $pdo->prepare('DELETE FROM comments WHERE id = ?');
                $stmt->execute([$subjectId]);
            }

            $pdo->commit();
            return $filename;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

}
