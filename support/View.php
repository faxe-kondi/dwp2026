<?php

class View
{
    /** Render a view with the supplied data and current authentication state. */
    public static function render(string $view, array $data = []): void
    {
        if (!isset($data['auth']) && isset($GLOBALS['auth'])) {
            $data['auth'] = $GLOBALS['auth'];
        }
        extract($data, EXTR_SKIP);
        include dirname(__DIR__) . '/views/' . $view . '.php';
    }

    /** Render a page with shared layout data and page-specific values. */
    public static function renderPage(string $view, array $data = []): void
    {
        require_once dirname(__DIR__) . '/services/PageLayoutService.php';
        self::render($view, array_merge(PageLayoutService::getData(), $data, [
            'auth' => $GLOBALS['auth'],
        ]));
    }
}
