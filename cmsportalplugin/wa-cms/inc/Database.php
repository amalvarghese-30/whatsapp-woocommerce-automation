<?php

declare(strict_types=1);

namespace WACMS;

final class Database
{
    public const SCHEMA_VERSION = 6;

    public static function submissionsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wa_cms_submissions';
    }

    public static function mediaTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wa_cms_media';
    }

    public static function eventsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wa_cms_events';
    }

    public static function migrate(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $installed = (int) get_option('wa_cms_schema_version', 0);
        if ($installed >= self::SCHEMA_VERSION) {
            Settings::seedIfNeeded();

            return;
        }

        $charset = $wpdb->get_charset_collate();
        $submissions = self::submissionsTable();
        $media = self::mediaTable();
        $events = self::eventsTable();
        $versions = Versions::table();

        dbDelta("CREATE TABLE {$submissions} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ref varchar(24) NOT NULL,
            submission_id varchar(64) NOT NULL DEFAULT '',
            sender varchar(64) NOT NULL DEFAULT '',
            status varchar(16) NOT NULL DEFAULT 'NEW',
            title text,
            description longtext,
            short_description text,
            ai_tags longtext,
            retailer_tag varchar(255) NOT NULL DEFAULT '',
            category_id bigint(20) unsigned DEFAULT NULL,
            category_label varchar(255) NOT NULL DEFAULT '',
            audience varchar(32) NOT NULL DEFAULT 'unknown',
            mrp varchar(64) NOT NULL DEFAULT '',
            base_price varchar(64) NOT NULL DEFAULT '',
            sale_price varchar(64) NOT NULL DEFAULT '',
            margin varchar(64) NOT NULL DEFAULT '',
            margin_mode varchar(16) NOT NULL DEFAULT 'auto',
            margin_default varchar(64) NOT NULL DEFAULT '',
            margin_override varchar(64) NOT NULL DEFAULT '',
            margin_source varchar(32) NOT NULL DEFAULT '',
            mrp_overridden tinyint(1) NOT NULL DEFAULT 0,
            woo_draft_id bigint(20) unsigned DEFAULT NULL,
            woo_product_id bigint(20) unsigned DEFAULT NULL,
            woo_permalink varchar(500) NOT NULL DEFAULT '',
            woo_status varchar(32) NOT NULL DEFAULT '',
            woo_tag_ids longtext,
            description_version int(11) unsigned NOT NULL DEFAULT 0,
            title_version int(11) unsigned NOT NULL DEFAULT 0,
            published_at datetime DEFAULT NULL,
            publish_lock_token varchar(64) NOT NULL DEFAULT '',
            publish_locked_at datetime DEFAULT NULL,
            raw_text longtext,
            analysis longtext,
            error longtext,
            product_id bigint(20) unsigned DEFAULT NULL,
            permalink varchar(500) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ref (ref),
            KEY status (status),
            KEY created_at (created_at),
            KEY category_id (category_id),
            KEY margin_source (margin_source),
            KEY woo_product_id (woo_product_id),
            KEY woo_status (woo_status)
        ) {$charset};");

        dbDelta("CREATE TABLE {$media} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ref varchar(24) NOT NULL,
            type varchar(16) NOT NULL,
            name varchar(255) NOT NULL DEFAULT '',
            mime varchar(128) NOT NULL DEFAULT '',
            checksum varchar(64) NOT NULL DEFAULT '',
            storage_backend varchar(24) NOT NULL DEFAULT 'db_base64',
            storage_key varchar(255) NOT NULL DEFAULT '',
            file_size bigint(20) unsigned NOT NULL DEFAULT 0,
            payload longtext NOT NULL,
            sort_order int(11) NOT NULL DEFAULT 0,
            is_primary tinyint(1) NOT NULL DEFAULT 0,
            include_in_product tinyint(1) NOT NULL DEFAULT 1,
            attachment_id bigint(20) unsigned DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ref (ref),
            KEY ref_type (ref, type),
            KEY ref_checksum (ref, checksum),
            KEY storage_backend (storage_backend),
            KEY include_in_product (include_in_product)
        ) {$charset};");

        dbDelta("CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ref varchar(24) NOT NULL,
            action varchar(64) NOT NULL,
            actor varchar(128) NOT NULL DEFAULT '',
            details longtext,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ref (ref),
            KEY created_at (created_at),
            KEY action (action),
            KEY actor (actor),
            KEY ref_action (ref, action),
            KEY action_created (action, created_at)
        ) {$charset};");

        dbDelta("CREATE TABLE {$versions} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ref varchar(24) NOT NULL,
            field varchar(16) NOT NULL,
            version int(11) unsigned NOT NULL DEFAULT 0,
            value longtext,
            source varchar(64) NOT NULL DEFAULT '',
            actor varchar(128) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ref_field_version (ref, field, version),
            KEY ref_field (ref, field)
        ) {$charset};");

        update_option('wa_cms_schema_version', self::SCHEMA_VERSION, false);
        Settings::seedIfNeeded();
    }

    public static function find(string $ref): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . self::submissionsTable() . ' WHERE ref = %s LIMIT 1', $ref),
            ARRAY_A
        );

        return is_array($row) ? self::decode($row) : null;
    }

    public static function all(string $status = ''): array
    {
        global $wpdb;

        $table = self::submissionsTable();
        $sql = "SELECT * FROM {$table}";
        if ($status !== '') {
            $sql .= $wpdb->prepare(' WHERE status = %s', $status);
        }
        $sql .= ' ORDER BY created_at DESC, id DESC';

        $rows = $wpdb->get_results($sql, ARRAY_A);

        return array_map([self::class, 'decode'], is_array($rows) ? $rows : []);
    }

    public static function query(array $args = []): array
    {
        global $wpdb;

        $table = self::submissionsTable();
        $where = ['1=1'];
        $params = [];
        $status = strtoupper(trim((string) ($args['status'] ?? '')));
        if ($status !== '' && $status !== 'ALL') {
            $where[] = 'status = %s';
            $params[] = $status;
        }
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(ref LIKE %s OR title LIKE %s OR description LIKE %s OR retailer_tag LIKE %s OR category_label LIKE %s OR ai_tags LIKE %s OR raw_text LIKE %s OR woo_tag_ids LIKE %s)';
            for ($i = 0; $i < 8; $i++) {
                $params[] = $like;
            }
        }
        $categoryId = (int) ($args['category_id'] ?? 0);
        if ($categoryId > 0) {
            $where[] = 'category_id = %d';
            $params[] = $categoryId;
        }
        $tag = trim((string) ($args['tag'] ?? ''));
        if ($tag !== '') {
            $like = '%' . $wpdb->esc_like($tag) . '%';
            $where[] = '(ai_tags LIKE %s OR woo_tag_ids LIKE %s OR retailer_tag LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $from = self::validDate((string) ($args['date_from'] ?? ''));
        if ($from !== '') {
            $where[] = 'created_at >= %s';
            $params[] = $from . ' 00:00:00';
        }
        $to = self::validDate((string) ($args['date_to'] ?? ''));
        if ($to !== '') {
            $where[] = 'created_at <= %s';
            $params[] = $to . ' 23:59:59';
        }
        $clause = implode(' AND ', $where);
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $clause, $params));

        $orderMap = [
            'ref' => 'ref',
            'title' => 'title',
            'status' => 'status',
            'category' => 'category_label',
            'created' => 'created_at',
            'margin' => 'margin_source',
            'id' => 'id',
        ];
        $orderBy = $orderMap[(string) ($args['orderby'] ?? '')] ?? 'created_at';
        $order = strtoupper((string) ($args['order'] ?? '')) === 'ASC' ? 'ASC' : 'DESC';
        $perPage = min(200, max(1, (int) ($args['per_page'] ?? 20)));
        $paged = max(1, (int) ($args['paged'] ?? 1));
        $offset = ($paged - 1) * $perPage;
        $sql = 'SELECT * FROM ' . $table . ' WHERE ' . $clause . ' ORDER BY ' . $orderBy . ' ' . $order . ', id DESC LIMIT %d OFFSET %d';
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($params, [$perPage, $offset])), ARRAY_A);

        return [
            'rows' => array_map([self::class, 'decode'], is_array($rows) ? $rows : []),
            'total' => $total,
        ];
    }

    public static function counts(): array
    {
        global $wpdb;

        $counts = ['ALL' => 0, 'NEW' => 0, 'PROCESSING' => 0, 'PUBLISHED' => 0, 'CANCELLED' => 0, 'FAILED' => 0];
        $rows = $wpdb->get_results('SELECT status, COUNT(*) AS total FROM ' . self::submissionsTable() . ' GROUP BY status', ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $status = strtoupper((string) ($row['status'] ?? ''));
            $counts[$status] = (int) ($row['total'] ?? 0);
            $counts['ALL'] += (int) ($row['total'] ?? 0);
        }

        return $counts;
    }

    public static function insertIntake(array $data): array
    {
        global $wpdb;

        $ref = strtoupper(trim((string) ($data['ref'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{8}$/', $ref)) {
            $ref = strtoupper(bin2hex(random_bytes(4)));
            while (self::find($ref) !== null) {
                $ref = strtoupper(bin2hex(random_bytes(4)));
            }
        }

        $transform = [
            'submission_id' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'sender' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'status' => static function ($v): string {
                $status = strtoupper(trim((string) $v));
                return in_array($status, ['NEW', 'PROCESSING', 'PUBLISHED', 'FAILED', 'CANCELLED'], true) ? $status : 'NEW';
            },
            'title' => static fn ($v) => (string) $v,
            'description' => static fn ($v) => (string) $v,
            'short_description' => static fn ($v) => (string) $v,
            'ai_tags' => static fn ($v) => self::json(self::stringList($v)),
            'retailer_tag' => static fn ($v) => mb_substr((string) $v, 0, 255),
            'category_id' => static fn ($v) => !empty($v) ? (int) $v : null,
            'category_label' => static fn ($v) => mb_substr((string) $v, 0, 255),
            'audience' => static fn ($v) => mb_substr((string) $v, 0, 32),
            'mrp' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'base_price' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'sale_price' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'margin' => static fn ($v) => mb_substr((string) $v, 0, 64),
            'margin_mode' => static fn ($v) => mb_substr((string) $v, 0, 16),
            'margin_source' => static fn ($v) => mb_substr((string) $v, 0, 32),
            'mrp_overridden' => static fn ($v) => !empty($v) ? 1 : 0,
            'woo_draft_id' => static fn ($v) => !empty($v) ? (int) $v : null,
            'woo_product_id' => static fn ($v) => !empty($v) ? (int) $v : null,
            'woo_permalink' => static fn ($v) => mb_substr((string) $v, 0, 500),
            'woo_status' => static fn ($v) => mb_substr((string) $v, 0, 32),
            'woo_tag_ids' => static fn ($v) => self::json(self::idList($v)),
            'raw_text' => static fn ($v) => (string) $v,
            'analysis' => static fn ($v) => self::json($v),
        ];
        $fields = [];
        foreach ($transform as $key => $callback) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $fields[$key] = $callback($data[$key]);
        }
        if (isset($fields['woo_permalink']) && $fields['woo_permalink'] !== '') {
            $fields['permalink'] = $fields['woo_permalink'];
        }

        $now = current_time('mysql');
        $existing = self::find($ref);
        if ($existing !== null) {
            $merged = [];
            foreach ($fields as $key => $value) {
                $old = $existing[$key] ?? null;
                $empty = $value === '' || $value === null || $value === '[]';
                if (!$empty) {
                    $merged[$key] = $value;
                }
            }
            $merged['updated_at'] = $now;
            $wpdb->update(self::submissionsTable(), $merged, ['ref' => $ref]);
            self::log($ref, 'intake_retried', 'WhatsApp retry', 'whatsapp');

            return self::find($ref) ?? [];
        }

        $wpdb->insert(self::submissionsTable(), array_merge($fields, [
            'ref' => $ref,
            'status' => 'NEW',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        self::log($ref, 'received', 'WhatsApp intake', 'whatsapp');

        return self::find($ref) ?? [];
    }

    public static function addMedia(string $ref, string $type, string $name, string $mime, string $payload, array $extra = []): bool
    {
        global $wpdb;

        if (self::find($ref) === null) {
            return false;
        }

        $type = in_array($type, ['image', 'video', 'video_thumb'], true) ? $type : 'image';
        $name = mb_substr($name, 0, 255);
        $checksum = strtolower(trim((string) ($extra['checksum'] ?? '')));
        if ($checksum === '' && $payload !== '') {
            $checksum = hash('sha256', $payload);
        }

        if ($checksum !== '') {
            $existsByChecksum = $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM ' . self::mediaTable() . ' WHERE ref = %s AND type = %s AND checksum = %s LIMIT 1',
                $ref,
                $type,
                $checksum
            ));
            if ($existsByChecksum !== null) {
                if (!empty($extra['attachment_id'])) {
                    self::updateMedia($ref, (int) $existsByChecksum, ['attachment_id' => (int) $extra['attachment_id']]);
                }
                return true;
            }
        }

        $exists = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . self::mediaTable() . ' WHERE ref = %s AND type = %s AND name = %s LIMIT 1',
            $ref,
            $type,
            $name
        ));
        if ($exists !== null) {
            if (!empty($extra['attachment_id'])) {
                self::updateMedia($ref, (int) $exists, ['attachment_id' => (int) $extra['attachment_id']]);
            }
            return true;
        }

        $next = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(MAX(sort_order), 0) + 1 FROM ' . self::mediaTable() . ' WHERE ref = %s',
            $ref
        ));

        $storageBackend = (string) ($extra['storage_backend'] ?? MediaStorage::BACKEND_LEGACY_DB);
        $storageKey = (string) ($extra['storage_key'] ?? '');
        $fileSize = (int) ($extra['file_size'] ?? 0);

        return $wpdb->insert(self::mediaTable(), [
            'ref' => $ref,
            'type' => $type,
            'name' => $name,
            'mime' => mb_substr($mime, 0, 128),
            'checksum' => mb_substr($checksum, 0, 64),
            'storage_backend' => mb_substr($storageBackend, 0, 24),
            'storage_key' => mb_substr($storageKey, 0, 255),
            'file_size' => max(0, $fileSize),
            'payload' => $storageBackend === MediaStorage::BACKEND_FILESYSTEM && $storageKey !== '' ? '' : $payload,
            'sort_order' => isset($extra['sort_order']) ? (int) $extra['sort_order'] : $next,
            'is_primary' => !empty($extra['is_primary']) ? 1 : 0,
            'include_in_product' => array_key_exists('include_in_product', $extra) && empty($extra['include_in_product']) ? 0 : 1,
            'attachment_id' => !empty($extra['attachment_id']) ? (int) $extra['attachment_id'] : null,
            'created_at' => current_time('mysql'),
        ]) !== false;
    }

    /**
     * Atomically claim a submission for publishing using a lease token.
     * Prevents two concurrent workers or cron invocations from publishing the same submission twice.
     */
    public static function claimForPublish(string $ref, int $leaseSeconds = 300): bool
    {
        global $wpdb;

        $ref = strtoupper(trim($ref));
        if ($ref === '') {
            return false;
        }

        $token = bin2hex(random_bytes(16));
        $now = current_time('mysql');
        $staleBefore = gmdate('Y-m-d H:i:s', time() - max(30, $leaseSeconds));
        $table = self::submissionsTable();

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = 'PROCESSING',
                 error = '',
                 publish_lock_token = %s,
                 publish_locked_at = %s,
                 updated_at = %s
             WHERE ref = %s
               AND status NOT IN ('PUBLISHED', 'CANCELLED')
               AND (publish_lock_token = '' OR publish_locked_at IS NULL OR publish_locked_at < %s)",
            $token,
            $now,
            $now,
            $ref,
            $staleBefore
        ));

        return (int) $affected === 1;
    }

    public static function releasePublishLock(string $ref): void
    {
        global $wpdb;

        $ref = strtoupper(trim($ref));
        if ($ref === '') {
            return;
        }

        $wpdb->update(
            self::submissionsTable(),
            [
                'publish_lock_token' => '',
                'publish_locked_at' => null,
                'updated_at' => current_time('mysql'),
            ],
            ['ref' => $ref]
        );
    }

    public static function media(string $ref, string $type = ''): array
    {
        global $wpdb;

        $sql = 'SELECT * FROM ' . self::mediaTable() . ' WHERE ref = %s';
        $params = [$ref];
        if ($type !== '') {
            $sql .= ' AND type = %s';
            $params[] = $type;
        }
        $sql .= ' ORDER BY is_primary DESC, sort_order ASC, id ASC';

        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public static function mediaPreview(string $ref): array
    {
        global $wpdb;
        $table = self::mediaTable();
        $out = [
            'counts' => ['image' => 0, 'video' => 0, 'video_thumb' => 0],
            'image' => null,
            'video' => null,
            'thumb' => null,
        ];

        $counts = $wpdb->get_results($wpdb->prepare(
            'SELECT type, COUNT(*) AS total FROM ' . $table . ' WHERE ref = %s GROUP BY type',
            $ref
        ), ARRAY_A);
        foreach (is_array($counts) ? $counts : [] as $row) {
            $type = (string) ($row['type'] ?? '');
            if ($type === 'image') {
                $images = (int) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . $table . ' WHERE ref = %s AND type = %s AND name NOT LIKE %s',
                    $ref,
                    'image',
                    'thumb-%'
                ));
                $out['counts']['image'] = $images;
                $out['counts']['video_thumb'] = max(0, (int) ($row['total'] ?? 0) - $images);
            } elseif (isset($out['counts'][$type])) {
                $out['counts'][$type] = (int) ($row['total'] ?? 0);
            }
        }

        $queries = [
            'image' => "type = %s AND name NOT LIKE 'thumb-%' AND is_primary = 1",
            'video' => 'type = %s',
            'thumb' => "(type = %s OR (type = 'image' AND name LIKE 'thumb-%'))",
        ];
        $params = [
            'image' => [$ref, 'image'],
            'video' => [$ref, 'video'],
            'thumb' => [$ref, 'video_thumb'],
        ];
        foreach ($queries as $slot => $where) {
            $sql = 'SELECT id, name, mime, payload, attachment_id FROM ' . $table . ' WHERE ref = %s AND (' . $where . ') ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1';
            $row = $wpdb->get_row($wpdb->prepare($sql, $params[$slot]), ARRAY_A);
            if (!is_array($row)) {
                $row = $wpdb->get_row($wpdb->prepare(
                    'SELECT id, name, mime, payload, attachment_id FROM ' . $table . ' WHERE ref = %s AND type = %s ORDER BY is_primary DESC, sort_order ASC, id ASC LIMIT 1',
                    $ref,
                    $slot === 'image' ? 'image' : ($slot === 'video' ? 'video' : 'video_thumb')
                ), ARRAY_A);
            }
            if (is_array($row)) {
                $out[$slot] = $row;
            }
        }

        return $out;
    }

    public static function update(string $ref, array $fields): ?array
    {
        global $wpdb;

        $allowed = [
            'status', 'title', 'description', 'short_description', 'ai_tags',
            'retailer_tag', 'category_id', 'category_label', 'audience',
            'mrp', 'base_price', 'sale_price', 'margin', 'margin_mode', 'margin_default', 'margin_override',
            'margin_source', 'mrp_overridden', 'woo_draft_id', 'woo_product_id', 'woo_permalink', 'woo_status',
            'woo_tag_ids', 'description_version', 'title_version', 'published_at',
            'submission_id', 'raw_text', 'error', 'product_id', 'permalink', 'analysis',
        ];
        $clean = [];
        foreach ($fields as $key => $value) {
            if (in_array($key, $allowed, true)) {
                $clean[$key] = $value;
            }
        }
        if ($clean === []) {
            return self::find($ref);
        }

        $clean['updated_at'] = current_time('mysql');
        foreach (['ai_tags', 'analysis'] as $key) {
            if (array_key_exists($key, $clean) && !is_string($clean[$key])) {
                $clean[$key] = self::json($clean[$key]);
            }
        }
        if (array_key_exists('woo_tag_ids', $clean) && !is_string($clean['woo_tag_ids'])) {
            $clean['woo_tag_ids'] = self::json(self::idList($clean['woo_tag_ids']));
        }
        foreach (['woo_draft_id', 'woo_product_id', 'product_id', 'category_id'] as $key) {
            if (array_key_exists($key, $clean) && $clean[$key] === '') {
                $clean[$key] = null;
            }
        }

        $wpdb->update(self::submissionsTable(), $clean, ['ref' => $ref]);

        return self::find($ref);
    }

    public static function updateMedia(string $ref, int $id, array $fields): bool
    {
        global $wpdb;

        $allowed = ['sort_order' => '%d', 'is_primary' => '%d', 'include_in_product' => '%d', 'attachment_id' => '%d'];
        $clean = [];
        foreach ($fields as $key => $value) {
            if (isset($allowed[$key])) {
                $clean[$key] = $value === '' || $value === null ? null : (int) $value;
            }
        }
        if ($clean === []) {
            return false;
        }

        return $wpdb->update(self::mediaTable(), $clean, ['ref' => $ref, 'id' => $id]) !== false;
    }

    public static function deleteMedia(string $ref, int $id): bool
    {
        global $wpdb;

        return $wpdb->delete(self::mediaTable(), ['ref' => $ref, 'id' => $id]) !== false;
    }

    public static function delete(string $ref): void
    {
        global $wpdb;

        $wpdb->delete(self::submissionsTable(), ['ref' => $ref]);
        $wpdb->delete(self::mediaTable(), ['ref' => $ref]);
        $wpdb->delete(Versions::table(), ['ref' => $ref]);
    }

    public static function log(string $ref, string $action, string $details = '', string $actor = ''): void
    {
        global $wpdb;

        if ($actor === '') {
            $actor = is_admin() && function_exists('wp_get_current_user')
                ? (string) wp_get_current_user()->user_login
                : 'system';
        }

        $wpdb->insert(self::eventsTable(), [
            'ref' => $ref,
            'action' => mb_substr($action, 0, 64),
            'actor' => mb_substr($actor, 0, 128),
            'details' => $details,
            'created_at' => current_time('mysql'),
        ]);
    }

    public static function events(string $ref): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT * FROM ' . self::eventsTable() . ' WHERE ref = %s ORDER BY id DESC LIMIT 100', $ref),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    private static function decode(array $row): array
    {
        foreach (['ai_tags', 'analysis', 'woo_tag_ids'] as $key) {
            if (isset($row[$key]) && is_string($row[$key])) {
                $decoded = json_decode($row[$key], true);
                $row[$key] = is_array($decoded) ? $decoded : [];
            }
        }

        return $row;
    }

    private static function json($value): string
    {
        return wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    private static function stringList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $value), static fn (string $item): bool => trim($item) !== ''));
    }

    private static function idList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value), static fn (int $id): bool => $id > 0)));
    }

    private static function validDate(string $value): string
    {
        $value = trim($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }
}
