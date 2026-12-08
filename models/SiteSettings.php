<?php
require_once __DIR__ . '/../db.php';

class SiteSettings
{
    private static ?array $settings = null;

    /** Return a site setting from the cached database settings. */
    public static function get(string $key): string
    {
        if (self::$settings === null) {
            $stmt = Database::connect()->query(
                'SELECT setting_key, setting_value FROM site_settings'
            );
            self::$settings = [];
            foreach ($stmt->fetchAll() as $setting) {
                self::$settings[$setting['setting_key']] = $setting['setting_value'];
            }
        }

        return (string) (self::$settings[$key] ?? '');
    }

    /** Return a valid color setting or the supplied fallback. */
    public static function getColor(string $key, string $fallback): string
    {
        $color = self::get($key);
        return preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color)
            ? $color
            : $fallback;
    }

    /** Count visible posts, members, and comments for the About page. */
    public static function getAboutStats(): array
    {
        $stmt = Database::connect()->query(
            'SELECT
                (SELECT COUNT(*)
                 FROM posts
                 JOIN users ON users.id = posts.user_id
                 WHERE NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = users.id)) AS posts,
                (SELECT COUNT(*) FROM users
                 WHERE NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = users.id)) AS members,
                (SELECT COUNT(*)
                 FROM comments
                 JOIN users AS commenters ON commenters.id = comments.user_id
                 JOIN posts ON posts.id = comments.post_id
                 JOIN users AS post_owners ON post_owners.id = posts.user_id
                 WHERE NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = commenters.id)
                   AND NOT EXISTS (SELECT 1 FROM user_bans WHERE user_id = post_owners.id)) AS comments'
        );
        $stats = $stmt->fetch();

        return [
            'posts' => (int) $stats['posts'],
            'members' => (int) $stats['members'],
            'comments' => (int) $stats['comments'],
        ];
    }

    /** Persist multiple settings atomically and clear the settings cache. */
    public static function updateMany(array $settings): void
    {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            foreach ($settings as $key => $value) {
                $stmt->execute([$key, $value]);
            }
            $pdo->commit();
            self::$settings = null;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
