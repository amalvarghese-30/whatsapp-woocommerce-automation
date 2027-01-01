<?php

declare(strict_types=1);

namespace WACMS;

use WP_List_Table;

final class ListTable extends WP_List_Table
{

    public array $rows = [];

    public int $total = 0;

    public function __construct()
    {
        parent::__construct([
            'singular' => 'wa_cms_row',
            'plural' => 'wa_cms_rows',
            'ajax' => false,
        ]);
    }

    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'ref' => 'Ref',
            'title' => 'Title',
            'description' => 'Description',
            'media' => 'Media',
            'pricing' => 'Pricing',
            'category' => 'Category',
            'tags' => 'Tags',
            'status' => 'Status',
            'margin' => 'Margin',
            'created' => 'Date',
            'actions' => 'Actions',
        ];
    }

    protected function get_sortable_columns(): array
    {
        return [
            'ref' => ['ref', false],
            'title' => ['title', false],
            'category' => ['category', false],
            'status' => ['status', false],
            'margin' => ['margin', false],
            'created' => ['created', true],
        ];
    }

    protected function get_bulk_actions(): array
    {
        return [
            'bulk_publish' => 'Publish selected',
            'bulk_cancel' => 'Cancel selected',
            'bulk_delete' => 'Delete selected',
        ];
    }

    protected function get_views(): array
    {
        $base = admin_url('admin.php?page=wa-cms');
        $counts = Database::counts();
        $current = strtoupper((string) ($_GET['status'] ?? ''));
        $views = [
            'all' => sprintf('<a href="%s" class="%s">All <span class="count">(%d)</span></a>', esc_url($base), $current === '' ? 'current' : '', $counts['ALL']),
        ];
        foreach (['NEW', 'PROCESSING', 'PUBLISHED', 'CANCELLED', 'FAILED'] as $status) {
            $views[strtolower($status)] = sprintf(
                '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
                esc_url(add_query_arg('status', $status, $base)),
                $current === $status ? 'current' : '',
                esc_html(ucfirst(strtolower($status))),
                $counts[$status]
            );
        }

        return $views;
    }

    public function prepare_items(): void
    {
        $perPage = (int) get_user_option('wa_cms_per_page') ?: 20;
        if (isset($_REQUEST['per_page'])) {
            $perPage = (int) $_REQUEST['per_page'];
        }
        $perPage = min(200, max(1, $perPage));
        $result = Database::query([
            'status' => (string) ($_GET['status'] ?? ''),
            'search' => (string) ($_REQUEST['s'] ?? ''),
            'category_id' => (int) ($_GET['wa_category'] ?? 0),
            'tag' => (string) ($_GET['wa_tag'] ?? ''),
            'date_from' => (string) ($_GET['wa_from'] ?? ''),
            'date_to' => (string) ($_GET['wa_to'] ?? ''),
            'orderby' => (string) ($_GET['orderby'] ?? ''),
            'order' => (string) ($_GET['order'] ?? ''),
            'per_page' => $perPage,
            'paged' => (int) ($_GET['paged'] ?? 1),
        ]);
        $this->rows = $result['rows'];
        $this->items = $this->rows;
        $this->total = $result['total'];
        $this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
        $this->set_pagination_args([
            'total_items' => $this->total,
            'per_page' => $perPage,
            'total_pages' => (int) ceil($this->total / $perPage),
        ]);
    }

    public function column_cb($item): string
    {
        return '<input type="checkbox" name="ref[]" value="' . esc_attr((string) $item['ref']) . '" />';
    }

    public function column_default($item, $column_name): string
    {
        return '';
    }

    public function column_ref($item): string
    {
        $ref = (string) $item['ref'];
        $html = '<strong>' . esc_html($ref) . '</strong>';
        if ((string) ($item['woo_product_id'] ?? '') !== '') {
            $html .= '<br><small>#' . esc_html((string) $item['woo_product_id']) . '</small>';
        }
        $events = Database::events($ref);
        $recent = (string) ($events[0]['action'] ?? '');
        $html .= $recent !== '' ? '<br><small>' . esc_html($recent) . '</small>' : '';
        $permalink = trim((string) ($item['woo_permalink'] ?? ''));
        if ($permalink !== '') {
            $html .= '<br><a href="' . esc_url($permalink) . '" target="_blank" rel="noopener noreferrer">View Live</a>';
        }

        return $html;
    }

    public function column_title($item): string
    {
        $title = trim((string) ($item['title'] ?? ''));

        return $title !== ''
            ? '<strong>' . esc_html(mb_substr($title, 0, 90)) . '</strong>'
            : '<em>Untitled</em>';
    }

    public function column_description($item): string
    {
        $text = trim((string) ($item['description'] ?? ''));
        if ($text === '') {
            $text = trim((string) ($item['short_description'] ?? ''));
        }

        return $text !== '' ? esc_html(mb_substr($text, 0, 160)) : '<span class="wa-cms-muted">—</span>';
    }

    public function column_media($item): string
    {
        $preview = Database::mediaPreview((string) $item['ref']);
        $counts = (array) ($preview['counts'] ?? []);
        $image = self::previewTag($preview['image'] ?? null);
        $videoSource = ($preview['thumb'] ?? null) !== null ? $preview['thumb'] : ($preview['video'] ?? null);
        $video = self::previewTag($videoSource);
        if ($image === '') {
            $image = '<span class="wa-cms-muted">—</span>';
        }
        if ($video === '') {
            $video = '<span class="wa-cms-muted">—</span>';
        }

        return '<div class="wa-cms-media-pair">' . $image . $video . '</div>'
            . '<br><small>' . sprintf('%d img / %d vid', (int) ($counts['image'] ?? 0), (int) ($counts['video'] ?? 0)) . '</small>';
    }

    private static function previewTag(?array $media): string
    {
        if ($media === null) {
            return '';
        }
        $name = (string) ($media['name'] ?? 'media');
        $mime = trim((string) ($media['mime'] ?? ''));

        // Fast path: already-published WooCommerce attachment thumbnail URL
        $attachmentId = (int) ($media['attachment_id'] ?? 0);
        if ($attachmentId > 0 && function_exists('wp_get_attachment_image_url')) {
            $url = wp_get_attachment_image_url($attachmentId, 'thumbnail');
            if (is_string($url) && $url !== '') {
                return '<img class="wa-cms-thumb" src="' . esc_url($url) . '" alt="' . esc_attr($name) . '" title="' . esc_attr($name) . '" loading="lazy" />';
            }
        }

        // For videos without a thumbnail, show a lightweight badge instead of inlining huge MP4 base64
        if (str_starts_with($mime, 'video/')) {
            return '<span class="wa-cms-chip" title="' . esc_attr($name) . '">🎥</span>';
        }

        $rawPayload = (string) ($media['payload'] ?? '');
        if ($rawPayload === '' && class_exists(MediaStorage::class)) {
            $rawPayload = MediaStorage::readBase64($media);
        } elseif ($rawPayload !== '' && str_starts_with($rawPayload, 'file:') && class_exists(MediaStorage::class)) {
            $rawPayload = MediaStorage::readBase64($media);
        }
        $payload = preg_replace('/\s+/', '', $rawPayload) ?? '';
        if ($mime === '' || $payload === '' || strlen($payload) > 2500000 || preg_match('#^[a-zA-Z0-9.+-]+/[a-zA-Z0-9.+-]+$#', $mime) !== 1) {
            return '';
        }
        if (base64_decode($payload, true) === false) {
            return '';
        }
        $src = 'data:' . $mime . ';base64,' . $payload;

        if (str_starts_with($mime, 'image/')) {
            return '<img class="wa-cms-thumb" src="' . esc_attr($src) . '" alt="' . esc_attr($name) . '" title="' . esc_attr($name) . '" loading="lazy" />';
        }

        return '<video class="wa-cms-thumb" src="' . esc_attr($src) . '" preload="metadata" muted title="' . esc_attr($name) . '"></video>';
    }

    public function column_pricing($item): string
    {
        $rows = [];
        foreach ([
            'MRP' => (string) ($item['mrp'] ?? ''),
            'Sale' => (string) ($item['sale_price'] ?? ''),
        ] as $label => $value) {
            $rows[] = '<small>' . esc_html($label) . ': ' . esc_html($value !== '' ? '₹' . $value : '—') . '</small>';
        }

        if (!empty($item['mrp_overridden'])) {
            $rows[] = '<span class="wa-cms-chip override">MRP overridden by margin</span>';
        }

        return implode('<br>', $rows);
    }

    public function column_category($item): string
    {
        $label = trim((string) ($item['category_label'] ?? ''));
        if ($label === '' && (int) ($item['category_id'] ?? 0) > 0) {
            $label = WooRepository::categoryLabel((int) $item['category_id']);
        }

        return $label !== '' ? esc_html(mb_substr($label, 0, 80)) : '<span class="wa-cms-muted">not set</span>';
    }

    public function column_tags($item): string
    {
        $tags = is_array($item['ai_tags'] ?? null) ? $item['ai_tags'] : [];
        $retailer = trim((string) ($item['retailer_tag'] ?? ''));
        if ($retailer !== '') {
            array_unshift($tags, $retailer);
        }
        $html = '';
        foreach (array_slice(array_unique(array_map('strval', $tags)), 0, 5) as $tag) {
            $html .= '<span class="wa-cms-chip tag">' . esc_html(mb_substr($tag, 0, 40)) . '</span>';
        }

        return $html !== '' ? $html : '<span class="wa-cms-muted">—</span>';
    }

    public function column_status($item): string
    {
        $status = (string) ($item['status'] ?? 'NEW');
        $class = 'wa-cms-chip status status-' . sanitize_html_class(strtolower($status));

        return '<span class="' . esc_attr($class) . '">' . esc_html($status) . '</span>';
    }

    public function column_margin($item): string
    {
        $margin = trim((string) ($item['margin'] ?? ''));
        $source = trim((string) ($item['margin_source'] ?? ''));
        $html = '<span class="wa-cms-chip margin">' . esc_html($margin !== '' ? '₹' . $margin : '—') . '</span>';
        if ($source !== '') {
            $html .= '<br><small>' . esc_html($source) . '</small>';
        }

        return $html;
    }

    public function column_created($item): string
    {
        return esc_html((string) ($item['created_at'] ?? ''));
    }

    public function column_actions($item): string
    {
        $ref = (string) $item['ref'];
        $status = (string) ($item['status'] ?? 'NEW');
        $links = ['<a href="' . esc_url(admin_url('admin.php?page=wa-cms&wa_edit=' . rawurlencode($ref))) . '">Edit</a>'];
        $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wa-cms-audit&ref=' . rawurlencode($ref))) . '">Log</a>';

        if (in_array($status, ['NEW', 'FAILED', 'PROCESSING'], true)) {
            $links[] = self::actionButton($ref, 'publish', 'Publish');
        } elseif ($status === 'PUBLISHED') {
            $links[] = self::actionButton($ref, 'republish', 'Republish');
        }
        $links[] = self::actionButton($ref, 'regen_title', 'Regen title');
        $links[] = self::actionButton($ref, 'regen_description', 'Regen description');
        if (in_array($status, ['NEW', 'FAILED', 'PROCESSING'], true)) {
            $links[] = self::actionButton($ref, 'cancel', 'Cancel');
        }
        $links[] = self::actionButton($ref, 'delete', 'Delete', true);

        return implode(' ', $links);
    }

    private static function actionButton(string $ref, string $action, string $label, bool $confirm = false): string
    {
        return '<button type="submit" class="button-link" name="wa_row_action" value="'
            . esc_attr($action . ':' . $ref) . '"'
            . ($confirm ? ' data-wa-confirm="Delete this submission?"' : '') . '>'
            . esc_html($label) . '</button>';
    }
}
