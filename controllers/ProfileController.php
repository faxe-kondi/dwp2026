<?php
class ProfileController
{
    /** Load and render a public profile or the signed-in user's profile. */
    public static function show(): void
    {
        require_once dirname(__DIR__) . '/support/Auth.php';
        require_once dirname(__DIR__) . '/support/Csrf.php';
        require_once dirname(__DIR__) . '/models/User.php';
        require_once dirname(__DIR__) . '/models/Post.php';
        require_once dirname(__DIR__) . '/helpers/bootstrap.php';

        $isPrettyProfileRoute = defined('DS_PRETTY_PROFILE_ROUTE') && DS_PRETTY_PROFILE_ROUTE;
        $requestedUsername = $_GET['username'] ?? null;
        $requestedUserId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        $hasUsernameParameter = $isPrettyProfileRoute || array_key_exists('username', $_GET);
        $hasLegacyId = array_key_exists('id', $_GET);

        if ($hasUsernameParameter) {
            $viewer = is_string($requestedUsername) && $requestedUsername !== ''
                ? User::findByUsername($requestedUsername)
                : null;
            if ($viewer !== null && !$isPrettyProfileRoute) {
                $query = $_GET;
                unset($query['username'], $query['id']);
                $profileUrl = '@' . rawurlencode($viewer['username']);
                header('Location: ' . $profileUrl . ($query ? '?' . http_build_query($query) : ''), true, 301);
                exit;
            }
            $isOwnProfile = $viewer !== null
                && $GLOBALS['auth']->check()
                && (int) $viewer['id'] === (int) $GLOBALS['auth']->user()['id'];
        } elseif ($hasLegacyId) {
            $viewer = $requestedUserId !== false && $requestedUserId !== null && $requestedUserId > 0
                ? User::find($requestedUserId)
                : null;
            if ($viewer !== null) {
                $query = $_GET;
                unset($query['id']);
                $profileUrl = '@' . rawurlencode($viewer['username']);
                header('Location: ' . $profileUrl . ($query ? '?' . http_build_query($query) : ''), true, 301);
                exit;
            }
            $isOwnProfile = $viewer !== null
                && $GLOBALS['auth']->check()
                && (int) $viewer['id'] === (int) $GLOBALS['auth']->user()['id'];
        } else {
            $GLOBALS['auth']->requireLogin();
            $viewer = User::find((int) $GLOBALS['auth']->user()['id']);
            $isOwnProfile = true;
        }

        if (!$viewer) {
            if ($isOwnProfile) {
                $GLOBALS['auth']->logout();
                header('Location: index.php?route=login');
                exit;
            }

            http_response_code(404);
            exit('Profile not found.');
        }

        $blockState = $GLOBALS['auth']->check() && !$isOwnProfile
            ? User::getBlockState((int) $GLOBALS['auth']->user()['id'], (int) $viewer['id'])
            : ['blocked_by_viewer' => false, 'blocked_viewer' => false];
        $profileBlocked = $blockState['blocked_by_viewer'] || $blockState['blocked_viewer'];
        $user_posts = $profileBlocked
            ? []
            : array_map('ds_post_view', Post::findByUser((int) $viewer['id']));
        usort($user_posts, fn($a, $b) => ($b['profile_pinned'] <=> $a['profile_pinned']));
        $profile = ds_profile_view($viewer, count($user_posts));
        $isFollowingProfile = $GLOBALS['auth']->check()
            && !$isOwnProfile
            && !$profileBlocked
            && User::isFollowing((int) $GLOBALS['auth']->user()['id'], (int) $viewer['id']);
        $canManageProfile = $GLOBALS['auth']->check()
            && $GLOBALS['auth']->canModerate()
            && (int) $GLOBALS['auth']->user()['id'] !== (int) $viewer['id']
            && $viewer['role'] !== 'owner'
            && ($GLOBALS['auth']->role() === 'owner' || $viewer['role'] === 'user');

        require_once dirname(__DIR__) . '/support/View.php';
        View::renderPage('profile/show', compact(
            'profile',
            'viewer',
            'isOwnProfile',
            'blockState',
            'user_posts',
            'isFollowingProfile',
            'canManageProfile'
        ));
    }
}
