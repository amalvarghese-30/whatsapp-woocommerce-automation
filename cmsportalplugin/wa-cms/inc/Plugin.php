<?php

declare(strict_types=1);

namespace WACMS;

final class Plugin
{
    private static ?Plugin $instance = null;

    public static function instance(): Plugin
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        add_action('init', static function (): void {
            Database::migrate();
        }, 1);

        add_action('rest_api_init', [Rest::class, 'register']);
        add_action('admin_menu', [Admin::class, 'menu']);
        add_action('admin_init', [Admin::class, 'maybeHandle']);
        add_action('admin_enqueue_scripts', [Assets::class, 'enqueue']);
        add_filter('set_screen_option_wa_cms_per_page', static function ($status, $option, $value) {
            return $value;
        }, 10, 3);
        add_action('wa_cms_prune_audit', static function (): void {
            Audit::prune();
        });
        add_action('wa_cms_publish_submission', [Publisher::class, 'publishByRef'], 10, 1);
        add_action('admin_init', [self::class, 'maybeRunQueue']);
        if (!wp_next_scheduled('wa_cms_prune_audit')) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'weekly', 'wa_cms_prune_audit');
        }
    }

    public static function maybeRunQueue(): void
    {
        if (!Settings::directPublish()) {
            return;
        }
        $rows = Database::all('PROCESSING');
        foreach (array_slice($rows, 0, 5) as $row) {
            $ref = (string) ($row['ref'] ?? '');
            $updated = strtotime((string) ($row['updated_at'] ?? '')) ?: 0;
            if ($ref === '' || $updated > (time() - 60)) {
                continue;
            }
            Publisher::publishByRef($ref);
        }
    }
}
