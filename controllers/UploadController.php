<?php
class UploadController
{
    /** Render the upload form and create a post from a signed-in user's submission. */
    public static function show(): void
    {
        require_once dirname(__DIR__) . '/support/Auth.php';
        $auth = $GLOBALS['auth'];
        $auth->requireLogin();
        require_once dirname(__DIR__) . '/support/Csrf.php';
        require_once dirname(__DIR__) . '/support/AntiBot.php';
        require_once dirname(__DIR__) . '/services/PostService.php';

        $errors = [];
        $title = '';
        $caption = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Csrf::verifyOrFail();

            $submittedTitle = $_POST['title'] ?? '';
            $title = is_string($submittedTitle) ? trim($submittedTitle) : '';
            $submittedCaption = $_POST['caption'] ?? '';
            $caption = is_string($submittedCaption) ? trim($submittedCaption) : '';

            if (!AntiBot::verify('post_upload')) {
                $errors[] = 'We could not verify your request. Please try again.';
            } else {
                try {
                    $postService = new PostService();
                    $postId = $postService->createPost(
                        (int) $auth->user()['id'],
                        $title,
                        $caption,
                        $_FILES['photo'] ?? null
                    );
                    header('Location: index.php?route=post&id=' . $postId);
                    exit;
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                } catch (RateLimitException $e) {
                    $errors[] = $e->getMessage();
                } catch (RuntimeException $e) {
                    error_log('Post upload failed: ' . $e->getMessage());
                    $errors[] = 'Something went wrong saving your post. Please try again.';
                } catch (PDOException $e) {
                    error_log('Post creation failed: ' . $e->getMessage());
                    $errors[] = 'Something went wrong saving your post. Please try again.';
                }
            }
        }

        require_once dirname(__DIR__) . '/support/View.php';
        View::renderPage('posts/upload', compact('errors', 'title', 'caption'));
    }
}
