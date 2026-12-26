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
        add_filter('render_block', [self::class, 'appendVideosToGalleryBlock'], 10, 2);
        add_action('woocommerce_after_single_product_summary', [self::class, 'renderProductVideos'], 8);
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

    /** Append attached MP4 product videos below the WooCommerce block gallery. */
    public static function appendVideosToGalleryBlock(string $content, array $block): string
    {
        if (($block['blockName'] ?? '') !== 'woocommerce/product-image-gallery' || !is_product()) {
            return $content;
        }
        $html = self::productVideosHtml(get_the_ID());
        return $html !== '' ? ($content . $html) : $content;
    }

    /** Classic-theme fallback for WooCommerce single product pages. */
    public static function renderProductVideos(): void
    {
        if (!is_product()) {
            return;
        }
        echo self::productVideosHtml(get_the_ID());
    }

    private static function productVideosHtml(int $productId): string
    {
        static $rendered = [];
        if ($productId <= 0 || isset($rendered[$productId])) {
            return '';
        }

        $raw = (string) get_post_meta($productId, '_wc_video_gallery', true);
        $items = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($items) || $items === []) {
            return '';
        }

        $sources = [];
        foreach ($items as $entry) {
            $attId = is_array($entry) ? (int) ($entry['id'] ?? 0) : (int) $entry;
            if ($attId <= 0) {
                continue;
            }
            $url = (string) wp_get_attachment_url($attId);
            $mime = (string) get_post_mime_type($attId);
            if ($url === '' || ($mime !== '' && !str_starts_with($mime, 'video/'))) {
                continue;
            }
            $sources[] = ['url' => $url, 'mime' => $mime !== '' ? $mime : 'video/mp4'];
        }
        if ($sources === []) {
            return '';
        }

        $rendered[$productId] = true;
        $out = '<div class="wa-cms-product-videos" style="margin-top:16px;display:grid;gap:12px;">';
        foreach ($sources as $src) {
            $out .= '<div style="border-radius:12px;overflow:hidden;background:#000;border:1px solid rgba(0,0,0,0.08);">';
            $out .= '<video controls playsinline preload="metadata" style="width:100%;max-height:520px;display:block;object-fit:contain;">';
            $out .= '<source src="' . esc_url($src['url']) . '" type="' . esc_attr($src['mime']) . '">';
            $out .= 'Your browser does not support embedded videos.';
            $out .= '</video></div>';
        }
        $out .= '</div>';
        return $out;
    }
}
