<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/inc/Plugin.php';
require_once __DIR__ . '/inc/Settings.php';
require_once __DIR__ . '/inc/MarginService.php';
require_once __DIR__ . '/inc/WooRepository.php';
require_once __DIR__ . '/inc/Database.php';
require_once __DIR__ . '/inc/MediaStorage.php';
require_once __DIR__ . '/inc/Versions.php';
require_once __DIR__ . '/inc/Audit.php';
require_once __DIR__ . '/inc/Rest.php';
require_once __DIR__ . '/inc/Regenerator.php';
require_once __DIR__ . '/inc/Publisher.php';
require_once __DIR__ . '/inc/ListTable.php';
require_once __DIR__ . '/inc/Assets.php';
require_once __DIR__ . '/inc/Admin.php';

\WACMS\Plugin::instance()->boot();
