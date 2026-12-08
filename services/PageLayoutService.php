<?php
require_once __DIR__ . '/../support/Auth.php';
require_once __DIR__ . '/../models/SiteSettings.php';

class PageLayoutService
{
    /** Load shared layout data such as theme colors, contact details, and reports. */
    public static function getData(): array
    {
        $auth = $GLOBALS['auth'];
        $newReportCounts = [];

        if ($auth->canModerate()) {
            require_once __DIR__ . '/../models/ReportModeration.php';
            $newReportCounts = ReportModeration::getUnreadSubjectCounts((int) $auth->user()['id']);
        }

        return [
            'newReportCounts' => $newReportCounts,
            'primaryColor' => SiteSettings::getColor('color_primary', '#FF5A1F'),
            'secondaryColor' => SiteSettings::getColor('color_secondary', '#D6FF3F'),
            'footerContact' => trim(SiteSettings::get('contact')),
        ];
    }
}
