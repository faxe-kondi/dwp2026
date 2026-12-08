<?php
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/../db.php';
class Auth
{
    private ?array $currentUser = null;
    private bool $booted = false;

    public function __construct()
    {
        $this->boot();
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        Session::start();

        if (!empty($_SESSION['user_id'])) {
            $stmt = Database::connect()->prepare(
                'SELECT users.id, users.username,
                        EXISTS (SELECT 1 FROM user_bans WHERE user_id = users.id) AS is_banned,
                        roles.name AS role
                 FROM users
                 JOIN roles ON roles.id = users.role_id
                 WHERE users.id = ?
                 LIMIT 1'
            );
            $stmt->execute([(int) $_SESSION['user_id']]);
            $user = $stmt->fetch();

            if (!$user || $user['is_banned']) {
                $this->logout();
                return;
            }

            $this->currentUser = [
                'id'       => (int) $user['id'],
                'username' => $user['username'],
                'role'     => $user['role'],
            ];
            $_SESSION['username'] = $user['username'];
            $_SESSION['role'] = $user['role'];
        }
    }

    public function check(): bool
    {
        return $this->currentUser !== null;
    }

    public function user(): ?array
    {
        return $this->currentUser;
    }

    public function username(): ?string
    {
        return $this->currentUser['username'] ?? null;
    }

    public function role(): ?string
    {
        return $this->currentUser['role'] ?? null;
    }

    public function canModerate(): bool
    {
        return in_array($this->role(), ['owner', 'moderator'], true);
    }

    public function login(array $userRow): void
    {
        Session::regenerate();
        $_SESSION['user_id']  = (int) $userRow['id'];
        $_SESSION['username'] = $userRow['username'];
        $_SESSION['role']     = $userRow['role'] ?? 'user';

        $this->currentUser = [
            'id'       => (int) $userRow['id'],
            'username' => $userRow['username'],
            'role'     => $userRow['role'] ?? 'user',
        ];
    }

    public function logout(): void
    {
        Session::destroy();
        $this->currentUser = null;
    }

    public function requireLogin(): void
    {
        if (!$this->check()) {
            header('Location: index.php?route=login');
            exit;
        }
    }
}
