<?php
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/../db.php';
class Auth
{
    private ?array $currentUser = null;
    private bool $booted = false;

    /** Initialize the session and restore the current authenticated user. */
    public function __construct()
    {
        $this->boot();
    }

    /** Start the session and load the authenticated account once. */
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

    /** Check whether an authenticated user is present. */
    public function check(): bool
    {
        return $this->currentUser !== null;
    }

    /** Return the authenticated user's session data, if any. */
    public function user(): ?array
    {
        return $this->currentUser;
    }

    /** Return the authenticated user's username, if any. */
    public function username(): ?string
    {
        return $this->currentUser['username'] ?? null;
    }

    /** Return the authenticated user's role, if any. */
    public function role(): ?string
    {
        return $this->currentUser['role'] ?? null;
    }

    /** Check whether the current role can moderate content. */
    public function canModerate(): bool
    {
        return in_array($this->role(), ['owner', 'moderator'], true);
    }

    /** Store a user in the session and regenerate the session ID. */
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

    /** Clear the current session and authenticated user. */
    public function logout(): void
    {
        Session::destroy();
        $this->currentUser = null;
    }

    /** Redirect unauthenticated visitors to the login page. */
    public function requireLogin(): void
    {
        if (!$this->check()) {
            header('Location: index.php?route=login');
            exit;
        }
    }
}
