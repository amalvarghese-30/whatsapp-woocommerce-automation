<?php

declare(strict_types=1);

namespace WACMS;

final class Assets
{
    public static function enqueue(string $hook): void
    {
        if (strpos($hook, 'wa-cms') === false) {
            return;
        }
        $base = plugin_dir_url(dirname(__DIR__) . '/wa-cms.php');
        $path = dirname(__DIR__);
        $css = $base . 'assets/admin.css';
        $js = $base . 'assets/admin.js';
        $version = is_file($path . '/assets/admin.css') ? (string) filemtime($path . '/assets/admin.css') : '1';
        wp_enqueue_style('wa-cms-admin', $css, [], $version);
        wp_enqueue_script('wa-cms-admin', $js, [], $version, true);
        wp_add_inline_script('wa-cms-admin', 'window.waCms=' . wp_json_encode([
            'confirmDelete' => __('Delete this item? This cannot be undone.', 'wa-cms'),
            'confirmRestore' => __('Restore this version as a new version?', 'wa-cms'),
        ]) . ';', 'before');
    }
}
