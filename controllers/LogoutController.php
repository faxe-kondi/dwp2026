<?php
class LogoutController
{
    /** End the current user's session. */
    public static function logout(): void
    {
        require_once dirname(__DIR__) . '/support/Auth.php';

        $GLOBALS['auth']->logout();

        header('Location: index.php');
        exit;
    }
}
