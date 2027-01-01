<?php

declare(strict_types=1);

namespace WACMS;

use App\Pricing\MarginCalculator;

final class Admin
{
    public static function menu(): void
    {
        add_menu_page(
            'WA CMS',
            'WA CMS',
            'manage_options',
            'wa-cms',
            [self::class, 'page'],
            'dashicons-database',
            58
        );
        add_submenu_page('wa-cms', 'Products', 'Products', 'manage_options', 'wa-cms', [self::class, 'page']);
        add_submenu_page('wa-cms', 'Settings', 'Settings', 'manage_options', 'wa-cms-settings', [self::class, 'settingsPage']);
        add_submenu_page('wa-cms', 'Audit log', 'Audit log', 'manage_options', 'wa-cms-audit', [self::class, 'auditPage']);
    }

    public static function maybeHandle(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return;
        }

        $action = isset($_POST['wa_action']) ? sanitize_key(wp_unslash($_POST['wa_action'])) : '';
        $ref = isset($_POST['ref']) && is_string($_POST['ref'])
            ? strtoupper(sanitize_text_field(wp_unslash($_POST['ref'])))
            : '';
        if ($ref !== '') {
            self::handleRowAction($action, $ref);

            return;
        }

        $rowAction = isset($_POST['wa_row_action']) && is_string($_POST['wa_row_action'])
            ? sanitize_text_field(wp_unslash($_POST['wa_row_action']))
            : '';
        if ($rowAction !== '') {
            self::handleRowButton($rowAction);

            return;
        }

        if (str_starts_with($action, 'bulk_') || str_starts_with((string) ($_POST['action'] ?? ''), 'bulk_')) {
            self::handleBulk($action);

            return;
        }

        if ($action === 'process_pending') {
            check_admin_referer('wa_cms_process_pending');
            $rows = Database::all('NEW');
            $queued = 0;
            foreach ($rows as $row) {
                $ref = strtoupper((string) ($row['ref'] ?? ''));
                if ($ref === '') { continue; }
                $hasMedia = !empty(Database::media($ref));
                if (!$hasMedia) { continue; }
                Database::update($ref, ['status' => 'PROCESSING', 'error' => '']);
                Database::log($ref, 'process_queued', 'Manual background processing queued from admin', wp_get_current_user()->user_login ?: 'admin');
                Publisher::publishByRef($ref);
                $queued++;
            }
            self::redirect($queued > 0 ? 'direct_publish_on' : 'saved');
        }
        if ($action === 'toggle_direct_publish') {
            check_admin_referer('wa_cms_direct_publish');
            $enabled = !Settings::directPublish();
            Settings::setDirectPublish($enabled);
            Database::log(
                'settings',
                $enabled ? 'direct_publish_enabled' : 'direct_publish_disabled',
                $enabled ? 'Direct publish turned ON' : 'Direct publish turned OFF'
            );
            self::redirect($enabled ? 'direct_publish_on' : 'direct_publish_off');
        }

        if (in_array($action, ['save_settings', 'seed_margins', 'sync_taxonomy', 'prune_audit'], true)) {
            check_admin_referer('wa_cms_settings');
            $message = match ($action) {
                'save_settings' => self::saveSettings(),
                'seed_margins' => self::seedMargins(),
                'sync_taxonomy' => self::syncTaxonomy(),
                'prune_audit' => 'audit_pruned:' . Audit::prune(),
                default => '',
            };
            self::redirect($message, 'wa-cms-settings');
        }
    }

    public static function page(): void
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

        $table = new ListTable();
        $table->prepare_items();
        $directPublish = Settings::directPublish();
        echo '<div class="wrap wa-cms-wrap" data-wa-page="products">';
        echo '<div class="wa-cms-head"><h1>WA CMS</h1><span class="wa-cms-muted">'
            . ($directPublish
                ? 'Direct publish is ON — new submissions go live after media upload.'
                : 'Nothing reaches the store until Publish is clicked here.')
            . '</span></div>';
        self::notice();
        if ($directPublish) {
            echo '<div class="notice notice-warning wa-cms-direct-banner"><p><strong>Direct publish is ON.</strong> '
                . 'New submissions publish automatically after their media uploads. Existing rows are unchanged.</p></div>';
        }

        $editRef = isset($_GET['wa_edit']) ? strtoupper(sanitize_text_field(wp_unslash($_GET['wa_edit']))) : '';
        $editRow = $editRef !== '' ? Database::find($editRef) : null;
        if ($editRow !== null) {
            self::editor($editRow);
        }

        self::filterForm();
        echo '<form method="post" id="wa-cms-product-form">';
        echo '<div class="wa-cms-table-scroll">';
        $table->display();
        echo '</div>';
        self::bulkExtras();
        echo '</form>';
        echo '</div>';
    }

    public static function settingsPage(): void
    {
        $settings = Settings::get();
        echo '<div class="wrap wa-cms-wrap" data-wa-page="settings">';
        echo '<div class="wa-cms-head"><h1>WA CMS settings</h1><a class="button" href="' . esc_url(admin_url('admin.php?page=wa-cms')) . '">Products</a></div>';
        self::notice();
        echo '<form method="post">';
        wp_nonce_field('wa_cms_settings');
        echo '<input type="hidden" name="wa_action" value="save_settings" />';
        echo '<div class="wa-cms-grid">';

        echo '<section class="wa-cms-card"><h2>Global margin</h2>';
        echo '<table class="wa-cms-fields"><tbody>';
        self::numberField('Default margin (₹)', 'global_margin', (string) $settings['global_margin']);
        self::numberField('Apply default when sale price is below (₹)', 'global_below', (string) $settings['global_below']);
        echo '</tbody></table>';
        echo '<p class="wa-cms-muted">Fixed rupee amounts only. Original MRP is three times the fetched price; the selling price is the fetched price plus margin.</p>';
        echo '</section>';

        echo '<section class="wa-cms-card"><h2>Model settings</h2>';
        echo '<table class="wa-cms-fields"><tbody>';
        self::textField('Primary model', 'model_primary', (string) $settings['model']['primary']);
        self::textField('Fallback models', 'model_fallbacks', (string) $settings['model']['fallbacks']);
        self::textField('Temperature', 'model_temperature', (string) $settings['model']['temperature']);
        self::numberField('Max output tokens', 'model_max_tokens', (string) $settings['model']['max_tokens']);
        echo '</tbody></table>';
        echo '<p class="wa-cms-muted">API keys are read from the server environment and are never shown or stored here.</p>';
        echo '</section>';

        echo '<section class="wa-cms-card"><h2>Audit retention</h2>';
        echo '<table class="wa-cms-fields"><tbody>';
        self::numberField('Keep events for (days, 0 = forever)', 'audit_retention', (string) $settings['audit_retention']);
        echo '</tbody></table>';
        echo '</section>';

        echo '<section class="wa-cms-card wide"><h2>Prompt templates</h2>';
        foreach (['title', 'description'] as $field) {
            echo '<h3>' . esc_html(ucfirst($field)) . '</h3>';
            echo '<table class="wa-cms-fields"><tbody>';
            self::textareaField('System', 'prompt_' . $field . '_system', (string) $settings['prompts'][$field]['system'], 5);
            self::textareaField('Task', 'prompt_' . $field . '_task', (string) $settings['prompts'][$field]['task'], 5);
            echo '</tbody></table>';
        }
        echo '<h3>Additional templates</h3>';
        echo '<div id="wa-cms-custom-prompts">';
        foreach ($settings['custom_prompts'] as $name => $template) {
            self::customPromptRow((string) $name, $template);
        }
        self::customPromptRow('', ['system' => '', 'task' => '']);
        echo '</div>';
        echo '</section>';

        echo '<section class="wa-cms-card wide"><h2>Tag margin rules</h2>';
        echo '<p class="wa-cms-muted">Matched against Product SKU, AI tags, Woo tags, title and description. First match by priority wins.</p>';
        self::rulesTable('tag', $settings['tag_rules'], []);
        echo '</section>';

        echo '<section class="wa-cms-card wide"><h2>Category margin rules</h2>';
        echo '<p class="wa-cms-muted">Matched by real Woo category id first, then by category wording.</p>';
        self::rulesTable('category', $settings['category_rules'], WooRepository::categoryOptions());
        echo '</section>';

        echo '</div>';
        submit_button('Save settings');
        echo '</form>';

        echo '<div class="wa-cms-actions">';
        self::simpleAction('seed_margins', 'Restore seeded margin rules', 'wa_cms_settings');
        self::simpleAction('sync_taxonomy', 'Refresh Woo categories and tags', 'wa_cms_settings');
        self::simpleAction('prune_audit', 'Prune old audit events', 'wa_cms_settings');
        echo '</div>';
        echo '</div>';
    }

    public static function auditPage(): void
    {
        $args = [
            'ref' => (string) ($_GET['ref'] ?? ''),
            'action' => (string) ($_GET['wa_action_filter'] ?? ''),
            'actor' => (string) ($_GET['actor'] ?? ''),
            'date_from' => (string) ($_GET['wa_from'] ?? ''),
            'date_to' => (string) ($_GET['wa_to'] ?? ''),
            'per_page' => 40,
            'paged' => (int) ($_GET['paged'] ?? 1),
        ];
        $result = Audit::query($args);
        $eventId = (int) ($_GET['wa_event'] ?? 0);
        $event = $eventId > 0 ? Audit::event($eventId) : null;

        echo '<div class="wrap wa-cms-wrap" data-wa-page="audit">';
        echo '<div class="wa-cms-head"><h1>Audit log</h1><a class="button" href="' . esc_url(admin_url('admin.php?page=wa-cms')) . '">Products</a></div>';
        self::notice();

        echo '<form method="get" class="wa-cms-toolbar">';
        echo '<input type="hidden" name="page" value="wa-cms-audit" />';
        self::filterInput('Ref', 'ref', $args['ref'], 'text');
        self::filterInput('Actor', 'actor', $args['actor'], 'text');
        echo '<label>Action<select name="wa_action_filter"><option value="">All</option>';
        foreach (Audit::actions() as $row) {
            $name = (string) $row['action'];
            echo '<option value="' . esc_attr($name) . '"' . selected($args['action'], $name, false) . '>'
                . esc_html($name) . ' (' . (int) $row['total'] . ')</option>';
        }
        echo '</select></label>';
        self::filterInput('From', 'wa_from', $args['date_from'], 'date');
        self::filterInput('To', 'wa_to', $args['date_to'], 'date');
        submit_button('Filter', '', '', false);
        echo '</form>';

        if ($event !== null) {
            echo '<section class="wa-cms-card wide"><h2>Event #' . esc_html((string) $event['id']) . '</h2>';
            echo '<table class="wa-cms-fields"><tbody>';
            foreach (['id', 'ref', 'action', 'actor', 'created_at'] as $key) {
                self::staticField(ucfirst(str_replace('_', ' ', $key)), (string) ($event[$key] ?? ''));
            }
            echo '<tr><th scope="row">Details</th><td><div class="wa-cms-detail">' . esc_html((string) ($event['details'] ?? '')) . '</div></td></tr>';
            echo '</tbody></table>';
            $ref = (string) ($event['ref'] ?? '');
            if ($ref !== '') {
                echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=wa-cms&wa_edit=' . rawurlencode($ref))) . '">Open product</a>';
            }
            echo ' <a class="button" href="' . esc_url(admin_url('admin.php?page=wa-cms-audit')) . '">Back to log</a>';
            echo '</section>';
        }

        echo '<div class="wa-cms-table-scroll"><table class="widefat striped"><thead><tr>'
            . '<th>Time</th><th>Ref</th><th>Action</th><th>Actor</th><th>Details</th><th>View</th>'
            . '</tr></thead><tbody>';
        foreach ($result['rows'] as $row) {
            echo '<tr>'
                . '<td>' . esc_html((string) $row['created_at']) . '</td>'
                . '<td>' . esc_html((string) $row['ref']) . '</td>'
                . '<td>' . esc_html((string) $row['action']) . '</td>'
                . '<td>' . esc_html((string) $row['actor']) . '</td>'
                . '<td>' . esc_html(mb_substr((string) ($row['details'] ?? ''), 0, 220)) . '</td>'
                . '<td><a href="' . esc_url(admin_url('admin.php?page=wa-cms-audit&wa_event=' . (int) $row['id'])) . '">View</a></td>'
                . '</tr>';
        }
        echo '</tbody></table></div>';
        echo '<div class="wa-cms-pagination">' . paginate_links([
            'base' => add_query_arg('paged', '%#%'),
            'format' => '',
            'current' => max(1, (int) $args['paged']),
            'total' => (int) ceil($result['total'] / $args['per_page']),
        ]) . '</div>';
        echo '</div>';
    }

    private static function handleRowButton(string $rowAction): void
    {
        check_admin_referer('bulk-wa_cms_rows');
        $parts = explode(':', $rowAction, 2);
        if (count($parts) !== 2) {
            self::redirect('nothing_selected');
        }
        $action = sanitize_key($parts[0]);
        $ref = strtoupper(sanitize_text_field($parts[1]));
        if (!preg_match('/^[A-Z0-9]{8}$/', $ref)) {
            self::redirect('nothing_selected');
        }
        if (in_array($action, ['regen_title', 'regen_description'], true)) {
            self::redirect(self::regenerate($ref, $action === 'regen_title' ? 'title' : 'description'), 'wa-cms', ['wa_edit' => $ref]);
        }
        if (!in_array($action, ['publish', 'republish', 'cancel', 'delete'], true)) {
            self::redirect('nothing_selected');
        }
        $row = Database::find($ref);
        if ($row === null) {
            self::redirect('missing');
        }
        self::redirect(self::single($action, $row));
    }

    private static function handleRowAction(string $action, string $ref): void
    {
        if ($action === 'restore_version') {
            check_admin_referer('wa_cms_restore_' . $ref);
            $field = (string) ($_POST['version_field'] ?? '');
            $version = (int) ($_POST['version'] ?? 0);
            $restored = Versions::restore($ref, $field, $version);
            $message = $restored === null ? 'restore_failed' : 'restored:' . $ref . ':' . $field . ':' . (string) $restored['version'];
            self::redirect($message, 'wa-cms', ['wa_edit' => $ref]);
        }

        if ($action === 'save_product') {
            check_admin_referer('wa_cms_product_' . $ref);
            self::redirect(self::saveProduct($ref), 'wa-cms', ['wa_edit' => $ref]);
        }

        if (in_array($action, ['regen_title', 'regen_description'], true)) {
            check_admin_referer('wa_cms_regen_' . $ref);
            self::redirect(self::regenerate($ref, $action === 'regen_title' ? 'title' : 'description'), 'wa-cms', ['wa_edit' => $ref]);
        }

        if (in_array($action, ['publish', 'republish', 'cancel', 'delete'], true)) {
            check_admin_referer('wa_cms_' . $action . '_' . $ref);
            $row = Database::find($ref);
            if ($row === null) {
                self::redirect('missing');
            }
            self::redirect(self::single($action, $row));
        }
    }

    private static function handleBulk(string $action): void
    {
        check_admin_referer('bulk-wa_cms_rows');
        $refs = isset($_POST['ref']) && is_array($_POST['ref'])
            ? array_values(array_filter(array_map('strtoupper', array_map('sanitize_text_field', wp_unslash($_POST['ref'])))))
            : [];
        if ($refs === []) {
            self::redirect('nothing_selected');
        }
        if ($action === '') {
            $action = sanitize_key(wp_unslash($_POST['action'] ?? ''));
        }

        if ($action === 'bulk_category' || $action === 'bulk_tag') {
            self::redirect(self::bulkTaxonomy($refs, $action));
        }

        $mapped = match ($action) {
            'bulk_publish' => 'publish',
            'bulk_cancel' => 'cancel',
            'bulk_delete' => 'delete',
            default => '',
        };
        if ($mapped === '') {
            self::redirect('nothing_selected');
        }
        $done = 0;
        foreach ($refs as $ref) {
            $row = Database::find($ref);
            if ($row !== null && self::single($mapped, $row) !== '') {
                $done++;
            }
        }
        self::redirect((str_starts_with($action, 'bulk_') ? '' : 'bulk_') . $action . ':' . $done);
    }

    private static function bulkTaxonomy(array $refs, string $action): string
    {
        $done = 0;
        if ($action === 'bulk_category') {
            $id = (int) ($_POST['wa_bulk_category_id'] ?? 0);
            $options = WooRepository::categoryOptions();
            if ($id <= 0 || !isset($options[$id])) {
                return 'bulk_category_invalid';
            }
            $label = (string) $options[$id];
            foreach ($refs as $ref) {
                Database::update($ref, ['category_id' => $id, 'category_label' => $label]);
                Database::log($ref, 'bulk_category', 'Category set to ' . $label);
                $done++;
            }

            return 'bulk_category:' . $done;
        }

        $tagId = (int) ($_POST['wa_bulk_tag_id'] ?? 0);
        $options = WooRepository::tagOptions();
        if ($tagId <= 0 || !isset($options[$tagId])) {
            return 'bulk_tag_invalid';
        }
        foreach ($refs as $ref) {
            $row = Database::find($ref);
            if ($row === null) {
                continue;
            }
            $ids = is_array($row['woo_tag_ids'] ?? null) ? array_map('intval', $row['woo_tag_ids']) : [];
            $ids[] = $tagId;
            Database::update($ref, ['woo_tag_ids' => array_values(array_unique($ids))]);
            Database::log($ref, 'bulk_tag', 'Tag added: ' . $options[$tagId]);
            $done++;
        }

        return 'bulk_tag:' . $done;
    }

    private static function single(string $action, array $row): string
    {
        $ref = (string) $row['ref'];

        return match ($action) {
            'publish' => self::publish($ref, $row),
            'republish' => self::republish($ref, $row),
            'cancel' => self::cancel($ref),
            'delete' => self::delete($ref),
            default => '',
        };
    }

    private static function publish(string $ref, array $row): string
    {
        $status = (string) ($row['status'] ?? 'NEW');
        if ($status === 'CANCELLED') {
            return 'cancelled_cannot_publish';
        }
        if ($status === 'PUBLISHED') {
            return 'already_published';
        }
        $result = Publisher::publish($row);

        return $result['ok'] ? 'published:' . $ref : 'publish_failed:' . mb_substr($result['message'], 0, 120);
    }

    private static function republish(string $ref, array $row): string
    {
        if (($row['status'] ?? '') !== 'PUBLISHED') {
            return self::publish($ref, $row);
        }

        Database::log($ref, 'republish', 'Updating the published product with the current CMS row');
        $fresh = Database::find($ref) ?? $row;
        $result = Publisher::publish($fresh);

        return $result['ok'] ? 'republished:' . $ref : 'publish_failed:' . mb_substr($result['message'], 0, 120);
    }

    private static function cancel(string $ref): string
    {
        $row = Database::find($ref);
        if ($row !== null && ($row['status'] ?? '') === 'PUBLISHED') {
            return 'published_cannot_cancel';
        }

        Database::update($ref, ['status' => 'CANCELLED']);
        Database::log($ref, 'cancelled', 'Entry kept, not published');

        return 'cancelled:' . $ref;
    }

    private static function delete(string $ref): string
    {
        Database::delete($ref);
        Database::log($ref, 'deleted', 'Entry hard-deleted');

        return 'deleted:' . $ref;
    }

    private static function saveProduct(string $ref): string
    {
        $before = Database::find($ref);
        if ($before === null) {
            return 'missing';
        }
        $post = static fn (string $key): string => is_string($_POST[$key] ?? null) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
        $long = static fn (string $key): string => is_string($_POST[$key] ?? null) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : '';

        $categoryIdRaw = $post('category_id');
        $categoryId = ctype_digit($categoryIdRaw) ? (int) $categoryIdRaw : 0;
        $options = WooRepository::categoryOptions();
        if ($categoryId > 0 && $options !== [] && !isset($options[$categoryId])) {
            $categoryId = 0;
        }
        $categoryLabel = $categoryId > 0 && isset($options[$categoryId])
            ? (string) $options[$categoryId]
            : mb_substr($post('category_label'), 0, 255);

        $tagOptions = WooRepository::tagOptions();
        $tagIds = [];
        foreach ((array) ($_POST['woo_tag_ids'] ?? []) as $value) {
            $id = (int) $value;
            if ($id > 0 && ($tagOptions === [] || isset($tagOptions[$id]))) {
                $tagIds[] = $id;
            }
        }
        $aiTags = array_values(array_filter(array_map('trim', explode(',', $post('ai_tags')))));
        $basePrice = mb_substr($post('base_price'), 0, 64);
        $salePrice = mb_substr($post('sale_price'), 0, 64);
        $override = mb_substr($post('margin_override'), 0, 64);
        $mode = $post('margin_mode') === 'manual' ? 'manual' : 'auto';
        if ($mode !== 'manual') {
            $override = '';
        }

        $update = [
            'title' => mb_substr($post('title'), 0, 120),
            'description' => $long('description'),
            'short_description' => mb_substr($long('short_description'), 0, 500),
            'base_price' => $basePrice,
            'sale_price' => $salePrice,
            'mrp' => mb_substr($post('mrp'), 0, 64),
            'margin_override' => $override,
            'margin_mode' => $mode,
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'category_label' => $categoryLabel,
            'ai_tags' => $aiTags,
            'woo_tag_ids' => array_values(array_unique($tagIds)),
            'retailer_tag' => mb_substr($post('retailer_tag'), 0, 255),
            'audience' => mb_substr($post('audience'), 0, 32),
        ];
        if ($mode !== 'manual') {
            $update['margin'] = '';
            $update['margin_source'] = '';
        }

        $resolved = MarginService::apply(array_merge($before, $update), $ref);
        if ($resolved['margin'] !== null) {
            $update['margin'] = (string) $resolved['margin'];
            $update['margin_source'] = (string) $resolved['source'];
            if ($resolved['base_price'] !== '') {
                $update['base_price'] = $resolved['base_price'];
            }
            if ($resolved['mrp'] !== '') {
                $update['mrp'] = $resolved['mrp'];
            }
            if ($resolved['sale_price'] !== '') {
                $update['sale_price'] = $resolved['sale_price'];
            }
        }

        Database::update($ref, $update);
        self::saveMedia($ref);
        $after = Database::find($ref) ?? [];
        $changes = [];
        foreach (array_keys($update) as $field) {
            $old = self::stringify($before[$field] ?? '');
            $new = self::stringify($after[$field] ?? '');
            if ($old !== $new) {
                $changes[] = $field . ': ' . mb_substr($old, 0, 120) . ' => ' . mb_substr($new, 0, 120);
            }
        }
        Database::log($ref, 'edited', $changes === [] ? 'No changes' : implode(' | ', $changes));

        return 'edited:' . $ref;
    }

    private static function stringify($value): string
    {
        if (is_array($value)) {
            return wp_json_encode($value) ?: '';
        }

        return $value === null ? '' : (string) $value;
    }

    private static function saveMedia(string $ref): void
    {
        $media = Database::media($ref);
        $primaryRaw = isset($_POST['wa_media_primary']) ? (int) $_POST['wa_media_primary'] : 0;
        $includes = (array) ($_POST['wa_media_include'] ?? []);
        $orders = (array) ($_POST['wa_media_order'] ?? []);
        $deletes = array_map('intval', (array) ($_POST['wa_media_delete'] ?? []));
        foreach ($media as $item) {
            $id = (int) ($item['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            if (in_array($id, $deletes, true)) {
                Database::deleteMedia($ref, $id);
                Database::log($ref, 'media_deleted', 'Media #' . $id . ' removed');
                continue;
            }
            Database::updateMedia($ref, $id, [
                'include_in_product' => isset($includes[$id]) ? 1 : 0,
                'is_primary' => $primaryRaw === $id ? 1 : 0,
                'sort_order' => (int) ($orders[$id] ?? 0),
            ]);
        }
    }

    private static function regenerate(string $ref, string $field): string
    {
        $row = Database::find($ref);
        if ($row === null) {
            return 'missing';
        }
        $promptKey = isset($_POST['wa_prompt_key']) ? sanitize_key(wp_unslash($_POST['wa_prompt_key'])) : '';
        try {
            $value = $field === 'title'
                ? Regenerator::title($row, $promptKey)
                : Regenerator::description($row, $promptKey);
            $version = Versions::save($ref, $field, $value, 'regen:' . ($promptKey !== '' ? $promptKey : $field));
            Database::update($ref, [
                $field => $value,
                $field . '_version' => (int) ($version['version'] ?? 0),
            ]);
            Database::log($ref, 'regen_' . $field, mb_substr((string) ($row[$field] ?? ''), 0, 180) . ' => ' . mb_substr($value, 0, 180));

            return 'regen_' . $field . ':' . $ref;
        } catch (\Throwable $e) {
            $message = 'regen_failed:' . mb_substr($e->getMessage(), 0, 120);
            Database::log($ref, 'regen_failed', $message);

            return $message;
        }
    }

    private static function saveSettings(): string
    {
        Settings::update(Settings::fromRequest());
        Database::log('settings', 'settings_saved', 'CMS settings updated');

        return 'settings_saved';
    }

    private static function seedMargins(): string
    {
        Settings::reseed();
        Database::log('settings', 'margins_seeded', 'Seed margin rules restored');

        return 'margins_seeded';
    }

    private static function syncTaxonomy(): string
    {
        WooRepository::flush();
        $categories = count(WooRepository::categories(true));
        $tags = count(WooRepository::tags(true));
        Database::log('settings', 'taxonomy_synced', 'Categories: ' . $categories . ', tags: ' . $tags);

        return 'taxonomy_synced:' . $categories . ':' . $tags;
    }

    private static function editor(array $row): void
    {
        $ref = (string) $row['ref'];
        echo '<section class="wa-cms-card wide wa-cms-product-editor"><h2>Edit ' . esc_html($ref) . '</h2>';
        echo '<form method="post" class="wa-cms-product-form" action="' . esc_url(admin_url('admin.php?page=wa-cms')) . '">';
        wp_nonce_field('wa_cms_product_' . $ref);
        echo '<input type="hidden" name="wa_action" value="save_product" />';
        echo '<input type="hidden" name="ref" value="' . esc_attr($ref) . '" />';
        echo '<div class="wa-cms-grid">';

        echo '<div class="wa-cms-card"><h3>Content</h3><table class="wa-cms-fields"><tbody>';
        self::textField('Title', 'title', (string) ($row['title'] ?? ''));
        self::textareaField('Description', 'description', (string) ($row['description'] ?? ''), 9);
        self::textareaField('Short description', 'short_description', (string) ($row['short_description'] ?? ''), 3);
        self::textareaField('Raw WhatsApp text', 'raw_text', (string) ($row['raw_text'] ?? ''), 4);
        echo '</tbody></table></div>';

        echo '<div class="wa-cms-card"><h3>Pricing and margin</h3><table class="wa-cms-fields"><tbody>';
        self::textField('Fetched/base price (₹)', 'base_price', (string) ($row['base_price'] ?? ''));
        self::textField('Sale price (₹)', 'sale_price', (string) ($row['sale_price'] ?? ''));
        self::textField('MRP (₹)', 'mrp', (string) ($row['mrp'] ?? ''));
        self::textField('Manual margin override (₹)', 'margin_override', (string) ($row['margin_override'] ?? ''));
        echo '<tr><th scope="row">Margin mode</th><td><select name="margin_mode">'
            . '<option value="auto"' . selected($row['margin_mode'] ?? 'auto', 'auto', false) . '>Rules</option>'
            . '<option value="manual"' . selected($row['margin_mode'] ?? '', 'manual', false) . '>Manual</option>'
            . '</select></td></tr>';
        $resolution = MarginService::resolve($row);
        $margin = $resolution['margin'];
        $computedMrp = (string) ($resolution['mrp'] ?? '');
        $computedSale = (string) ($resolution['sale_price'] ?? '');
        self::staticField('Effective margin', $margin !== null ? '₹' . (string) $margin . ' (' . (string) $resolution['source'] . ')' : '—');
        self::staticField('Computed MRP', $computedMrp !== '' ? '₹' . $computedMrp : '—');
        self::staticField('Computed sale price', $computedSale !== '' ? '₹' . $computedSale : '—');
        echo '</tbody></table></div>';

        echo '<div class="wa-cms-card"><h3>Category and tags</h3><table class="wa-cms-fields"><tbody>';
        self::categoryField($row);
        echo '<tr><th scope="row">Woo tags</th><td>';
        echo '<input type="search" data-wa-filter="wa_edit_tag_list" class="regular-text" placeholder="Search tags" autocomplete="off" />';
        echo '<select id="wa_edit_tag_list" name="woo_tag_ids[]" multiple size="8" style="width:100%;max-width:520px">';
        $selected = is_array($row['woo_tag_ids'] ?? null) ? array_map('intval', $row['woo_tag_ids']) : [];
        foreach (WooRepository::tagOptions() as $id => $name) {
            echo '<option value="' . esc_attr((string) $id) . '"' . selected(in_array((int) $id, $selected, true), true, false) . '>'
                . esc_html($name) . '</option>';
        }
        echo '</select><p class="wa-cms-muted">Multi-select uses Ctrl/Cmd. Real WooCommerce tags only.</p></td></tr>';
        self::textField('AI / extra tags (comma separated)', 'ai_tags', implode(', ', is_array($row['ai_tags'] ?? null) ? array_map('strval', $row['ai_tags']) : []));
        self::textField('Product SKU', 'retailer_tag', (string) ($row['retailer_tag'] ?? ''));
        self::textField('Audience', 'audience', (string) ($row['audience'] ?? 'unknown'));
        echo '</tbody></table></div>';

        echo '</div>';
        self::mediaEditor($ref);
        submit_button('Save product');
        echo ' <a class="button" href="' . esc_url(admin_url('admin.php?page=wa-cms')) . '">Close</a>';
        echo '</form>';

        self::regenerationPanel($ref);
        self::versionsPanel($ref, 'title');
        self::versionsPanel($ref, 'description');
        echo '</section>';
    }

    private static function categoryField(array $row): void
    {
        $currentId = (int) ($row['category_id'] ?? 0);
        $options = WooRepository::categoryOptions();
        if ($currentId > 0 && !isset($options[$currentId])) {
            $options[$currentId] = (string) ($row['category_label'] ?? '') !== ''
                ? (string) $row['category_label']
                : 'Category ' . $currentId;
        }
        echo '<tr><th scope="row"><label for="wa_edit_category">Category</label></th><td>';
        echo '<input type="search" data-wa-filter="wa_edit_category" class="regular-text" placeholder="Search categories" autocomplete="off" />';
        echo '<select id="wa_edit_category" name="category_id" size="8" style="width:100%;max-width:520px">';
        echo '<option value="0">— No category —</option>';
        foreach ($options as $id => $label) {
            echo '<option value="' . esc_attr((string) $id) . '"' . selected($currentId, (int) $id, false) . '>'
                . esc_html($label) . '</option>';
        }
        echo '</select>';
        echo '<input type="hidden" name="category_label" value="' . esc_attr((string) ($row['category_label'] ?? '')) . '" />';
        echo '</td></tr>';
    }

    private static function mediaEditor(string $ref): void
    {
        $media = Database::media($ref);
        echo '<h3>Media</h3>';
        if ($media === []) {
            echo '<p class="wa-cms-muted">No media uploaded for this submission.</p>';

            return;
        }
        echo '<div class="wa-cms-media-row wa-cms-media-head" data-wa-media-head>'
            . '<span>Preview</span><span>Name / type</span><span>Order</span><span>Include</span><span>Primary</span><span>Delete</span>'
            . '</div>';
        echo '<div data-wa-media-list>';
        $primary = 0;
        foreach ($media as $item) {
            if (!empty($item['is_primary'])) {
                $primary = (int) $item['id'];
            }
            $id = (int) $item['id'];
            $mime = (string) ($item['mime'] ?? '');
            $attachmentId = (int) ($item['attachment_id'] ?? 0);
            $rawPayload = (string) ($item['payload'] ?? '');
            if (($rawPayload === '' || str_starts_with($rawPayload, 'file:')) && !str_starts_with($mime, 'video/') && class_exists(MediaStorage::class)) {
                $rawPayload = MediaStorage::readBase64($item);
            }
            $payload = preg_replace('/\s+/', '', $rawPayload) ?? '';
            echo '<div class="wa-cms-media-row" data-wa-media-row>';
            $thumbUrl = '';
            if ($attachmentId > 0 && function_exists('wp_get_attachment_image_url')) {
                $candidate = wp_get_attachment_image_url($attachmentId, 'thumbnail');
                if (is_string($candidate) && $candidate !== '') {
                    $thumbUrl = $candidate;
                }
            }
            if ($thumbUrl !== '') {
                echo '<img src="' . esc_url($thumbUrl) . '" alt="" loading="lazy" />';
            } elseif (str_starts_with($mime, 'image/') && $payload !== '' && strlen($payload) <= 2500000) {
                echo '<img src="' . esc_attr('data:' . $mime . ';base64,' . $payload) . '" alt="" loading="lazy" />';
            } elseif (str_starts_with($mime, 'video/')) {
                echo '<span class="wa-cms-chip" title="' . esc_attr((string) ($item['name'] ?? 'video')) . '">🎥</span>';
            } else {
                echo '<span class="wa-cms-muted">—</span>';
            }
            echo '<span>' . esc_html(mb_substr((string) ($item['name'] ?? ''), 0, 70))
                . '<br><small>' . esc_html((string) $item['type']) . ' · #' . esc_html((string) $id) . '</small>'
                . '<br><button type="button" class="button-link" data-wa-media-move="up">↑ Up</button>'
                . ' <button type="button" class="button-link" data-wa-media-move="down">↓ Down</button></span>';
            echo '<input type="number" name="wa_media_order[' . $id . ']" data-wa-order value="' . esc_attr((string) ($item['sort_order'] ?? 0)) . '" min="0" />';
            echo '<label><input type="checkbox" name="wa_media_include[' . $id . ']" data-wa-include value="1"' . checked(empty($item['include_in_product']), false, false) . ' /> Include</label>';
            echo '<label><input type="radio" name="wa_media_primary" data-wa-primary value="' . esc_attr((string) $id) . '"' . checked($primary, $id, false) . ' /> Primary</label>';
            echo '<label><input type="checkbox" name="wa_media_delete[]" data-wa-media-delete value="' . esc_attr((string) $id) . '" /> Delete</label>';
            echo '</div>';
        }
        echo '</div>';
    }

    private static function regenerationPanel(string $ref): void
    {
        $templates = Settings::prompts();
        echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=wa-cms')) . '" class="wa-cms-card wide">';
        wp_nonce_field('wa_cms_regen_' . $ref);
        echo '<input type="hidden" name="ref" value="' . esc_attr($ref) . '" />';
        echo '<h3>Regenerate copy</h3>';
        echo '<label>Prompt template <select name="wa_prompt_key">';
        foreach ($templates as $key => $template) {
            echo '<option value="' . esc_attr((string) $key) . '">' . esc_html((string) $key) . '</option>';
        }
        echo '</select></label> ';
        echo '<button type="submit" class="button" name="wa_action" value="regen_title">Regenerate title</button> ';
        echo '<button type="submit" class="button" name="wa_action" value="regen_description">Regenerate description</button>';
        echo '</form>';
    }

    private static function versionsPanel(string $ref, string $field): void
    {
        $versions = Versions::all($ref, $field);
        echo '<section class="wa-cms-card wide"><h3>' . esc_html(ucfirst($field)) . ' versions</h3>';
        if ($versions === []) {
            echo '<p class="wa-cms-muted">No saved versions yet.</p></section>';

            return;
        }
        foreach ($versions as $version) {
            echo '<div class="wa-cms-version">';
            echo '<strong>v' . esc_html((string) $version['version']) . '</strong> · '
                . esc_html((string) $version['source']) . ' · ' . esc_html((string) $version['created_at'])
                . '<div class="wa-cms-detail">' . esc_html(mb_substr((string) $version['value'], 0, 1800)) . '</div>';
            echo '<form method="post" action="' . esc_url(admin_url('admin.php?page=wa-cms')) . '" data-wa-confirm="Restore this version?">';
            wp_nonce_field('wa_cms_restore_' . $ref);
            echo '<input type="hidden" name="wa_action" value="restore_version" />';
            echo '<input type="hidden" name="ref" value="' . esc_attr($ref) . '" />';
            echo '<input type="hidden" name="version_field" value="' . esc_attr($field) . '" />';
            echo '<input type="hidden" name="version" value="' . esc_attr((string) $version['version']) . '" />';
            echo '<button type="submit" class="button">Restore as new version</button></form>';
            echo '</div>';
        }
        echo '</section>';
    }

    private static function customPromptRow(string $name, array $settings): void
    {
        echo '<div class="wa-cms-card" data-wa-rule-row>';
        self::textField('Template name', 'custom_prompt_name[]', $name);
        self::textareaField('System', 'custom_prompt_system[]', (string) ($settings['system'] ?? ''), 3);
        self::textareaField('Task', 'custom_prompt_task[]', (string) ($settings['task'] ?? ''), 3);
        echo '</div>';
    }

    private static function rulesTable(string $scope, array $rules, array $options): void
    {
        $prefix = $scope === 'tag' ? 'tag' : 'cat';
        $rules[] = [
            'id' => '', 'match' => '', 'category_id' => 0, 'margin' => 0,
            'above' => 0, 'premium_margin' => 0, 'priority' => count($rules), 'active' => 1,
        ];
        echo '<div id="wa-cms-' . esc_attr($scope) . '-rules">';
        echo '<div class="wa-cms-rule-head' . ($options === [] ? ' wa-cms-rule-head--tag' : '') . '" aria-hidden="true">';
        if ($options !== []) {
            echo '<span>Category</span>';
        }
        echo '<span>Match</span><span>Margin ₹</span><span>Above ₹</span><span>Premium ₹</span><span>Priority</span><span>On</span><span>Actions</span>';
        echo '</div>';
        foreach ($rules as $index => $rule) {
            echo '<div class="wa-cms-rule-row" data-wa-rule-row>';
            echo '<input type="hidden" name="' . esc_attr($prefix) . '_rule_id[]" value="' . esc_attr((string) ($rule['id'] ?? '')) . '" />';
            if ($options !== []) {
                echo '<select name="' . esc_attr($prefix) . '_category_id[]"><option value="0">Any category wording</option>';
                foreach ($options as $id => $label) {
                    echo '<option value="' . esc_attr((string) $id) . '"' . selected((int) ($rule['category_id'] ?? 0), (int) $id, false) . '>'
                        . esc_html(mb_substr($label, 0, 80)) . '</option>';
                }
                echo '</select>';
            } else {
                echo '<input type="hidden" name="' . esc_attr($prefix) . '_category_id[]" value="0" />';
            }
            echo '<input type="text" name="' . esc_attr($prefix) . '_match[]" placeholder="match text" value="' . esc_attr((string) ($rule['match'] ?? '')) . '" />';
            echo '<input type="number" name="' . esc_attr($prefix) . '_margin[]" placeholder="₹" value="' . esc_attr((string) ($rule['margin'] ?? 0)) . '" />';
            echo '<input type="number" name="' . esc_attr($prefix) . '_above[]" placeholder="above ₹" value="' . esc_attr((string) ($rule['above'] ?? 0)) . '" />';
            echo '<input type="number" name="' . esc_attr($prefix) . '_premium_margin[]" placeholder="premium ₹" value="' . esc_attr((string) ($rule['premium_margin'] ?? 0)) . '" />';
            echo '<input type="number" name="' . esc_attr($prefix) . '_priority[]" value="' . esc_attr((string) ($rule['priority'] ?? $index)) . '" />';
            echo '<label><input type="checkbox" name="' . esc_attr($prefix) . '_active[]" value="1"' . checked(empty($rule['active']), false, false) . ' /> On</label>';
            echo '<button type="button" class="button-link" data-wa-remove-rule>Remove</button>';
            echo '</div>';
        }
        echo '<div class="wa-cms-rule-row" data-wa-rule-template style="display:none">';
        echo '<input type="hidden" name="' . esc_attr($prefix) . '_rule_id[]" value="" />';
        echo '<input type="hidden" name="' . esc_attr($prefix) . '_category_id[]" value="0" />';
        echo '<input type="text" name="' . esc_attr($prefix) . '_match[]" value="" />';
        echo '<input type="number" name="' . esc_attr($prefix) . '_margin[]" value="0" />';
        echo '<input type="number" name="' . esc_attr($prefix) . '_above[]" value="0" />';
        echo '<input type="number" name="' . esc_attr($prefix) . '_premium_margin[]" value="0" />';
        echo '<input type="number" name="' . esc_attr($prefix) . '_priority[]" value="500" />';
        echo '<label><input type="checkbox" name="' . esc_attr($prefix) . '_active[]" value="1" checked="checked" /> On</label>';
        echo '<button type="button" class="button-link" data-wa-remove-rule>Remove</button>';
        echo '</div>';
        echo '<div class="wa-cms-rule-row" data-wa-rule-actions><button type="button" class="button" data-wa-add-rule="wa-cms-'
            . esc_attr($scope) . '-rules">Add rule</button></div>';
        echo '</div>';
    }

    private static function filterForm(): void
    {
        $categories = WooRepository::categoryOptions();
        $tags = WooRepository::tagOptions();
        echo '<div class="wa-cms-toolbar-row">';
        echo '<form method="get" class="wa-cms-toolbar">';
        echo '<input type="hidden" name="page" value="wa-cms" />';
        self::filterInput('Search', 's', (string) ($_GET['s'] ?? ''), 'search');
        echo '<label>Category<select name="wa_category"><option value="0">All</option>';
        foreach ($categories as $id => $label) {
            echo '<option value="' . esc_attr((string) $id) . '"' . selected((int) ($_GET['wa_category'] ?? 0), (int) $id, false) . '>'
                . esc_html(mb_substr($label, 0, 80)) . '</option>';
        }
        echo '</select></label>';
        echo '<label>Tag<select name="wa_tag"><option value="">All</option>';
        foreach ($tags as $id => $name) {
            echo '<option value="' . esc_attr($name) . '"' . selected((string) ($_GET['wa_tag'] ?? ''), $name, false) . '>'
                . esc_html($name) . '</option>';
        }
        echo '</select></label>';
        self::filterInput('From', 'wa_from', (string) ($_GET['wa_from'] ?? ''), 'date');
        self::filterInput('To', 'wa_to', (string) ($_GET['wa_to'] ?? ''), 'date');
        submit_button('Filter', '', '', false);
        echo '</form>';
        self::directPublishForm();
        echo '</div>';
    }

    private static function directPublishForm(): void
    {
        $enabled = Settings::directPublish();
        $confirm = $enabled
            ? 'Turn direct publish OFF? New submissions will wait for manual publish.'
            : 'Turn direct publish ON? New submissions will publish automatically after media upload.';
        echo '<form method="post" class="wa-cms-direct-form" data-wa-confirm="' . esc_attr($confirm) . '">';
        wp_nonce_field('wa_cms_direct_publish');
        echo '<input type="hidden" name="wa_action" value="toggle_direct_publish" />';
        echo '<span class="wa-cms-direct-state ' . ($enabled ? 'is-on' : 'is-off') . '">Direct publish: '
            . ($enabled ? 'ON' : 'OFF') . '</span>';
        echo '<button type="submit" class="button ' . ($enabled ? '' : 'button-primary') . '">'
            . ($enabled ? 'Turn OFF' : 'Turn ON') . '</button>';
        echo '</form>';
    }

    private static function bulkExtras(): void
    {
        echo '<div class="wa-cms-card"><h3>Bulk taxonomy update</h3><div class="wa-cms-actions">';
        echo '<select name="wa_bulk_category_id"><option value="0">Choose category</option>';
        foreach (WooRepository::categoryOptions() as $id => $label) {
            echo '<option value="' . esc_attr((string) $id) . '">' . esc_html(mb_substr($label, 0, 80)) . '</option>';
        }
        echo '</select>';
        echo '<button type="submit" class="button" name="wa_action" value="bulk_category">Apply category</button>';
        echo '<select name="wa_bulk_tag_id"><option value="0">Choose tag</option>';
        foreach (WooRepository::tagOptions() as $id => $name) {
            echo '<option value="' . esc_attr((string) $id) . '">' . esc_html($name) . '</option>';
        }
        echo '</select>';
        echo '<button type="submit" class="button" name="wa_action" value="bulk_tag">Add tag</button>';
        echo '</div><p class="wa-cms-muted">Select rows above first.</p></div>';
    }

    private static function simpleAction(string $action, string $label, string $nonce): void
    {
        echo '<form method="post" class="wa-cms-action-form">';
        wp_nonce_field($nonce);
        echo '<input type="hidden" name="wa_action" value="' . esc_attr($action) . '" />';
        echo '<button type="submit" class="button">' . esc_html($label) . '</button></form>';
    }

    private static function notice(): void
    {
        $msg = isset($_GET['wa_msg']) ? sanitize_text_field(wp_unslash($_GET['wa_msg'])) : '';
        if ($msg === '') {
            return;
        }
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(self::messageText($msg)) . '</p></div>';
    }

    private static function textField(string $label, string $name, string $value): void
    {
        echo '<tr><th scope="row"><label for="wa_f_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>'
            . '<input type="text" id="wa_f_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" class="regular-text" />'
            . '</td></tr>';
    }

    private static function numberField(string $label, string $name, string $value): void
    {
        echo '<tr><th scope="row"><label for="wa_f_' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>'
            . '<input type="number" id="wa_f_' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" min="0" class="regular-text" />'
            . '</td></tr>';
    }

    private static function textareaField(string $label, string $name, string $value, int $rows): void
    {
        echo '<tr><th scope="row"><label for="wa_f_' . esc_attr(str_replace('[]', '', $name)) . '">' . esc_html($label) . '</label></th><td>'
            . '<textarea id="wa_f_' . esc_attr(str_replace('[]', '', $name)) . '" name="' . esc_attr($name) . '" rows="' . $rows . '" class="large-text code">'
            . esc_textarea($value) . '</textarea></td></tr>';
    }

    private static function staticField(string $label, string $value): void
    {
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($value) . '</td></tr>';
    }

    private static function filterInput(string $label, string $name, string $value, string $type): void
    {
        echo '<label>' . esc_html($label) . '<input type="' . esc_attr($type) . '" name="' . esc_attr($name)
            . '" value="' . esc_attr($value) . '" /></label>';
    }

    private static function redirect(string $message, string $page = 'wa-cms', array $extra = []): void
    {
        $args = array_merge(['page' => $page, 'wa_msg' => rawurlencode($message)], $extra);
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private static function messageText(string $message): string
    {
        if ($message === 'direct_publish_on' || $message === 'direct_publish_off') {
            return $message === 'direct_publish_on'
                ? 'Direct publish is now ON. New submissions will publish automatically after media upload.'
                : 'Direct publish is now OFF. New submissions will wait for manual publish.';
        }
        if (str_starts_with($message, 'bulk_')) {
            [$action, $count] = array_pad(explode(':', $message, 2), 2, '0');

            return ucfirst(str_replace('_', ' ', $action)) . ': ' . (int) $count . ' row(s).';
        }

        return ucfirst(str_replace(['_', ':'], [' ', ' · '], $message));
    }
}
