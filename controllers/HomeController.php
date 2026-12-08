<?php
class HomeController
{
    /** Load homepage posts and recent comments, then render the page. */
    public static function index(): void
    {
        require_once dirname(__DIR__) . '/support/Auth.php';
        require_once dirname(__DIR__) . '/models/Post.php';
        require_once dirname(__DIR__) . '/models/Comment.php';
        require dirname(__DIR__) . '/helpers/bootstrap.php';
        $currentUser = $GLOBALS['auth']->user();
        $viewerId = $currentUser ? (int) $currentUser['id'] : null;
        $hot_posts = array_map('ds_post_view', Post::findHot($viewerId));
        $newest_posts = array_map('ds_post_view', Post::findNewest($viewerId));
        $pinned_posts = array_map('ds_post_view', Post::findFrontPinned($viewerId));
        $latest_comments = array_map(
            static function (array $comment): array {
                $comment['post_id'] = (int) $comment['post_id'];
                $comment['avatar_url'] = ds_user_avatar_url($comment, 44);
                $comment['time'] = ds_time_ago($comment['created_at']);
                return $comment;
            },
            Comment::findLatest($viewerId)
        );
        $heroPost = $newest_posts[0] ?? null;
        $heroImage = $heroPost ? ds_post_image_url($heroPost) : 'uploads/posts/placeholder1.webp';
        $heroAlt = $heroPost ? $heroPost['title'] : 'DEADSTOCK post';
        require_once dirname(__DIR__) . '/support/View.php';
        View::renderPage('home', compact(
            'heroImage',
            'heroAlt',
            'hot_posts',
            'newest_posts',
            'pinned_posts',
            'latest_comments'
        ));
    }
}
