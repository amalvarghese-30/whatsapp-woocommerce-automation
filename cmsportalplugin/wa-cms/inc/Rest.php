<?php

declare(strict_types=1);

namespace WACMS;

use WP_REST_Request;
use WP_REST_Response;

final class Rest
{
    public static function register(): void
    {
        register_rest_route('wa-cms/v1', '/intake', [
            'methods' => 'POST',
            'callback' => [self::class, 'intake'],
            'permission_callback' => [self::class, 'authorized'],
        ]);

        register_rest_route('wa-cms/v1', '/intake/(?P<ref>[A-Z0-9]{8})/finalize', [
            'methods' => 'POST',
            'callback' => [self::class, 'finalize'],
            'permission_callback' => [self::class, 'authorized'],
            'args' => [
                'ref' => ['required' => true],
            ],
        ]);

        register_rest_route('wa-cms/v1', '/intake/(?P<ref>[A-Z0-9]{8})/media', [
            'methods' => 'POST',
            'callback' => [self::class, 'media'],
            'permission_callback' => [self::class, 'authorized'],
            'args' => [
                'ref' => ['required' => true],
            ],
        ]);

        register_rest_route('wa-cms/v1', '/intake/(?P<ref>[A-Z0-9]{8})/media-chunk', [
            'methods' => 'POST',
            'callback' => [self::class, 'mediaChunk'],
            'permission_callback' => [self::class, 'authorized'],
            'args' => [
                'ref' => ['required' => true],
            ],
        ]);
    }

    public static function authorized(WP_REST_Request $request): bool
    {
        $sent = (string) $request->get_header('X-WA-CMS-TOKEN');
        $expected = defined('WA_CMS_INTAKE_TOKEN') ? (string) WA_CMS_INTAKE_TOKEN : '';

        return $expected !== '' && $sent !== '' && hash_equals($expected, $sent);
    }

    public static function intake(WP_REST_Request $request): WP_REST_Response
    {
        $json = $request->get_json_params();
        if (!is_array($json)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'json body required'], 400);
        }

        $ref = strtoupper(trim((string) ($json['ref'] ?? '')));
        $existed = $ref !== '' && Database::find($ref) !== null;
        $payload = [
            'submission_id' => (string) ($json['submission_id'] ?? ''),
            'sender' => (string) ($json['sender'] ?? ''),
            'status' => strtoupper(trim((string) ($json['status'] ?? ''))),
            'title' => (string) ($json['title'] ?? ''),
            'description' => (string) ($json['description'] ?? ''),
            'short_description' => (string) ($json['short_description'] ?? ''),
            'ai_tags' => self::stringList($json['ai_tags'] ?? []),
            'retailer_tag' => (string) ($json['retailer_tag'] ?? ''),
            'category_id' => (int) ($json['category_id'] ?? 0),
            'category_label' => (string) ($json['category_label'] ?? ''),
            'audience' => (string) ($json['audience'] ?? 'unknown'),
            'mrp' => (string) ($json['mrp'] ?? ''),
            'base_price' => (string) ($json['base_price'] ?? ''),
            'sale_price' => (string) ($json['sale_price'] ?? ''),
            'margin' => (string) ($json['margin'] ?? ''),
            'margin_mode' => (string) ($json['margin_mode'] ?? 'auto'),
            'margin_source' => (string) ($json['margin_source'] ?? ''),
            'mrp_overridden' => !empty($json['mrp_overridden']) ? 1 : 0,
            'woo_draft_id' => (int) ($json['woo_draft_id'] ?? 0),
            'woo_product_id' => (int) ($json['woo_product_id'] ?? 0),
            'woo_permalink' => (string) ($json['woo_permalink'] ?? ''),
            'woo_status' => (string) ($json['woo_status'] ?? ''),
            'woo_tag_ids' => self::idList($json['woo_tag_ids'] ?? []),
            'raw_text' => (string) ($json['raw_text'] ?? ''),
            'analysis' => is_array($json['analysis'] ?? null) ? $json['analysis'] : [],
        ];
        if ($existed) {
            $payload = array_intersect_key($payload, $json);
        }
        $submission = Database::insertIntake(array_merge(['ref' => $ref], $payload));

        if (empty($submission['ref'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'could not store submission'], 500);
        }

        if (!$existed) {
            $row = Database::find((string) $submission['ref']);
            if ($row !== null) {
                $resolved = MarginService::apply($row, (string) $row['ref']);
                if ($resolved['margin'] !== null) {
                    Database::update((string) $row['ref'], [
                        'base_price' => (string) $resolved['base_price'],
                        'sale_price' => (string) $resolved['sale_price'],
                        'mrp' => (string) $resolved['mrp'],
                        'margin' => (string) $resolved['margin'],
                        'margin_source' => (string) $resolved['source'],
                        'margin_mode' => $resolved['source'] === MarginService::MANUAL ? 'manual' : 'auto',
                    ]);
                    Database::log(
                        (string) $row['ref'],
                        'margin_resolved',
                        (string) $resolved['label'] . ' => ₹' . (string) $resolved['margin'] . ' · source ' . (string) $resolved['source'],
                        'system'
                    );
                }
            }
        }

        return new WP_REST_Response([
            'ok' => true,
            'ref' => (string) $submission['ref'],
            'idempotent' => $existed,
        ], 201);
    }

    public static function finalize(WP_REST_Request $request): WP_REST_Response
    {
        $ref = strtoupper((string) $request['ref']);
        $row = Database::find($ref);
        if ($row === null) {
            return new WP_REST_Response(['ok' => false, 'error' => 'unknown ref'], 404);
        }

        $status = strtoupper((string) ($row['status'] ?? 'NEW'));
        $json = $request->get_json_params();
        $forceRepublish = (is_array($json) && !empty($json['force_republish'])) || !empty($request->get_param('force_republish'));
        if ($status === 'PUBLISHED' && !$forceRepublish) {
            return new WP_REST_Response([
                'ok' => true,
                'published' => true,
                'already_published' => true,
                'direct_publish' => Settings::directPublish(),
                'status' => 'PUBLISHED',
                'product_id' => (int) ($row['product_id'] ?? $row['woo_product_id'] ?? 0),
                'permalink' => (string) ($row['permalink'] ?? $row['woo_permalink'] ?? ''),
            ], 200);
        }

        if (!Settings::directPublish()) {
            return new WP_REST_Response([
                'ok' => true,
                'published' => false,
                'already_published' => false,
                'direct_publish' => false,
                'status' => $status,
            ], 200);
        }
        if ($status === 'CANCELLED') {
            return new WP_REST_Response([
                'ok' => false,
                'published' => false,
                'already_published' => false,
                'direct_publish' => true,
                'status' => 'CANCELLED',
                'error' => 'cancelled submissions cannot be published',
            ], 200);
        }
        if ($status === 'PROCESSING') {
            $delay = Settings::publishDelaySeconds();
            if (!wp_next_scheduled('wa_cms_publish_submission', [$ref])) {
                wp_schedule_single_event(time() + $delay, 'wa_cms_publish_submission', [$ref]);
            }
            return new WP_REST_Response([
                'ok' => true,
                'published' => false,
                'already_published' => false,
                'direct_publish' => true,
                'status' => 'PROCESSING',
                'queued' => true,
                'delay_seconds' => $delay,
                'ref' => $ref,
            ], 200);
        }
        if ($status === 'FAILED') {
            // Allow retry by moving back to processing when finalize called again? No: keep explicit.
            return new WP_REST_Response([
                'ok' => false,
                'published' => false,
                'already_published' => false,
                'direct_publish' => true,
                'status' => 'FAILED',
                'error' => trim((string) ($row['error'] ?? '')) ?: 'a previous publish attempt failed',
            ], 200);
        }

        $delay = Settings::publishDelaySeconds();
        Database::update($ref, ['status' => 'PROCESSING', 'error' => '']);
        Database::log($ref, 'auto_publish_queued', 'Direct publish enabled; scheduled in ' . $delay . 's', 'system');
        if (!wp_next_scheduled('wa_cms_publish_submission', [$ref])) {
            wp_schedule_single_event(time() + $delay, 'wa_cms_publish_submission', [$ref]);
        }

        return new WP_REST_Response([
            'ok' => true,
            'published' => false,
            'already_published' => false,
            'direct_publish' => true,
            'status' => 'PROCESSING',
            'queued' => true,
            'delay_seconds' => $delay,
            'ref' => $ref,
        ], 200);
    }

    public static function media(WP_REST_Request $request): WP_REST_Response
    {
        $ref = strtoupper((string) $request['ref']);
        $json = $request->get_json_params();
        $row = Database::find($ref);
        if (!is_array($json) || $row === null) {
            return new WP_REST_Response(['ok' => false, 'error' => 'unknown ref'], 404);
        }
        if (($row['status'] ?? '') === 'PUBLISHED' && empty($json['allow_update'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'published submissions cannot accept more media; start a new submission'], 409);
        }

        $type = (string) ($json['type'] ?? 'image');
        if (!in_array($type, ['image', 'video', 'video_thumb'], true)) {
            $type = 'image';
        }
        $name = mb_substr((string) ($json['name'] ?? 'media'), 0, 255);
        $mime = strtolower(trim((string) ($json['mime'] ?? ($type === 'video' ? 'video/mp4' : 'image/jpeg'))));
        $base64 = preg_replace('/\s+/', '', (string) ($json['base64'] ?? '')) ?? '';

        if ($base64 === '' || strlen($base64) > 32 * 1024 * 1024) {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid payload'], 400);
        }
        $binary = base64_decode($base64, true);
        if ($binary === false || $binary === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid base64'], 400);
        }
        if (!self::mimeMatchesBytes($binary, $mime)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'mime does not match payload bytes'], 400);
        }

        $checksum = strtolower(trim((string) ($json['checksum'] ?? '')));
        if ($checksum !== '' && preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid checksum'], 400);
        }
        if ($checksum !== '' && !hash_equals($checksum, hash('sha256', $base64))) {
            return new WP_REST_Response(['ok' => false, 'error' => 'checksum mismatch'], 400);
        }
        if ($checksum === '') {
            $checksum = hash('sha256', $base64);
        }
        $attachmentId = !empty($json['attachment_id']) ? (int) $json['attachment_id'] : 0;
        $stored = MediaStorage::putBytes($ref, $binary, $mime);
        if (($stored['ok'] ?? false) !== true) {
            return new WP_REST_Response(['ok' => false, 'error' => (string) ($stored['error'] ?? 'could not store media')], 500);
        }

        $ok = Database::addMedia($ref, $type, $name, $mime, '', [
            'sort_order' => (int) ($json['sort_order'] ?? 0),
            'is_primary' => !empty($json['is_primary']) ? 1 : 0,
            'include_in_product' => array_key_exists('include_in_product', $json) ? !empty($json['include_in_product']) : true,
            'checksum' => $stored['checksum'],
            'storage_backend' => $stored['storage_backend'],
            'storage_key' => $stored['storage_key'],
            'file_size' => (int) $stored['file_size'],
            'attachment_id' => $attachmentId > 0 ? $attachmentId : null,
        ]);
        if (!$ok) {
            return new WP_REST_Response(['ok' => false, 'error' => 'could not store media'], 500);
        }

        return new WP_REST_Response([
            'ok' => true,
            'ref' => $ref,
            'type' => $type,
            'checksum' => $stored['checksum'],
            'storage_backend' => $stored['storage_backend'],
            'storage_key' => $stored['storage_key'],
            'file_size' => (int) $stored['file_size'],
        ], 201);
    }

    public static function mediaChunk(WP_REST_Request $request): WP_REST_Response
    {
        $ref = strtoupper((string) $request['ref']);
        $json = $request->get_json_params();
        $row = Database::find($ref);
        if (!is_array($json) || $row === null) {
            return new WP_REST_Response(['ok' => false, 'error' => 'unknown ref'], 404);
        }
        if (($row['status'] ?? '') === 'PUBLISHED' && empty($json['allow_update'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'published submissions cannot accept more media; start a new submission'], 409);
        }

        $uploadId = strtolower((string) ($json['upload_id'] ?? ''));
        $chunkIndex = (int) ($json['chunk_index'] ?? -1);
        $chunkTotal = (int) ($json['chunk_total'] ?? 0);
        $base64 = preg_replace('/\s+/', '', (string) ($json['base64'] ?? '')) ?? '';
        if (
            preg_match('/^[a-f0-9]{64}$/', $uploadId) !== 1
            || $chunkTotal < 1 || $chunkTotal > 256
            || $chunkIndex < 0 || $chunkIndex >= $chunkTotal
            || $base64 === '' || strlen($base64) > 2500000
            || preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $base64) !== 1
        ) {
            return new WP_REST_Response(['ok' => false, 'error' => 'invalid payload'], 400);
        }

        $chunkChecksum = strtolower(trim((string) ($json['chunk_checksum'] ?? '')));
        if ($chunkChecksum !== '' && (preg_match('/^[a-f0-9]{64}$/', $chunkChecksum) !== 1 || !hash_equals($chunkChecksum, hash('sha256', $base64)))) {
            return new WP_REST_Response(['ok' => false, 'error' => 'chunk checksum mismatch'], 400);
        }

        $type = (string) ($json['type'] ?? 'image');
        if (!in_array($type, ['image', 'video', 'video_thumb'], true)) {
            $type = 'image';
        }
        $name = mb_substr((string) ($json['name'] ?? 'media'), 0, 255);
        $mime = strtolower(trim((string) ($json['mime'] ?? ($type === 'video' ? 'video/mp4' : 'image/jpeg'))));
        $dir = self::chunkDir();
        if ($dir === '' || !wp_mkdir_p($dir)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'could not store media'], 500);
        }
        self::protectChunkDir($dir);

        $written = @file_put_contents(self::chunkPath($ref, $uploadId, $chunkIndex), $base64, LOCK_EX);
        if ($written === false || $written !== strlen($base64)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'could not store media'], 500);
        }

        if ($chunkIndex !== $chunkTotal - 1) {
            return new WP_REST_Response(['ok' => true, 'chunk' => $chunkIndex, 'chunks' => $chunkTotal], 201);
        }

        $assembled = '';
        for ($index = 0; $index < $chunkTotal; $index++) {
            $path = self::chunkPath($ref, $uploadId, $index);
            if (!is_file($path)) {
                self::removeChunks($ref, $uploadId, $chunkTotal);

                return new WP_REST_Response(['ok' => false, 'error' => 'missing chunks'], 409);
            }
            $assembled .= (string) file_get_contents($path);
        }

        $checksum = strtolower(trim((string) ($json['checksum'] ?? '')));
        if ($checksum !== '' && (preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1 || !hash_equals($checksum, hash('sha256', $assembled)))) {
            self::removeChunks($ref, $uploadId, $chunkTotal);

            return new WP_REST_Response(['ok' => false, 'error' => 'checksum mismatch'], 400);
        }
        if ($checksum === '') {
            $checksum = hash('sha256', $assembled);
        }

        $binary = base64_decode($assembled, true);
        if ($binary === false || $binary === '' || strlen($binary) > 64 * 1024 * 1024 || !self::mimeMatchesBytes($binary, $mime)) {
            self::removeChunks($ref, $uploadId, $chunkTotal);

            return new WP_REST_Response(['ok' => false, 'error' => 'invalid payload'], 400);
        }

        $attachmentId = !empty($json['attachment_id']) ? (int) $json['attachment_id'] : 0;
        $stored = MediaStorage::putBytes($ref, $binary, $mime);
        if (($stored['ok'] ?? false) !== true) {
            self::removeChunks($ref, $uploadId, $chunkTotal);

            return new WP_REST_Response(['ok' => false, 'error' => (string) ($stored['error'] ?? 'could not store media')], 500);
        }
        $ok = Database::addMedia($ref, $type, $name, $mime, '', [
            'sort_order' => (int) ($json['sort_order'] ?? 0),
            'is_primary' => !empty($json['is_primary']) ? 1 : 0,
            'include_in_product' => array_key_exists('include_in_product', $json) ? !empty($json['include_in_product']) : true,
            'checksum' => $stored['checksum'],
            'storage_backend' => $stored['storage_backend'],
            'storage_key' => $stored['storage_key'],
            'file_size' => (int) $stored['file_size'],
            'attachment_id' => $attachmentId > 0 ? $attachmentId : null,
        ]);
        self::removeChunks($ref, $uploadId, $chunkTotal);
        if (!$ok) {
            return new WP_REST_Response(['ok' => false, 'error' => 'could not store media'], 500);
        }

        return new WP_REST_Response([
            'ok' => true,
            'ref' => $ref,
            'type' => $type,
            'chunks' => $chunkTotal,
            'checksum' => $stored['checksum'],
            'storage_backend' => $stored['storage_backend'],
            'storage_key' => $stored['storage_key'],
            'file_size' => (int) $stored['file_size'],
        ], 201);
    }

    public static function mimeMatchesBytes(string $binary, string $mime): bool
    {
        if (strlen($binary) < 12) {
            return false;
        }
        $head = substr($binary, 0, 16);
        $brand = substr($binary, 8, 12);

        return match ($mime) {
            'image/jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'image/png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
            'image/gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'image/webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence' => substr($head, 4, 4) === 'ftyp'
                && preg_match('/^(heic|heix|hevc|mif1|msf1|heim|heis)/', $brand) === 1,
            'video/mp4' => substr($head, 4, 4) === 'ftyp',
            'video/quicktime' => substr($head, 4, 4) === 'ftyp' && str_starts_with($brand, 'qt'),
            'video/3gpp', 'video/3gp', 'video/3gpp2' => substr($head, 4, 4) === 'ftyp' && str_starts_with(strtolower($brand), '3gp'),
            default => true,
        };
    }

    private static function chunkDir(): string
    {
        $uploads = wp_upload_dir();
        $basedir = (string) ($uploads['basedir'] ?? '');
        if ($basedir === '' || !empty($uploads['error'])) {
            return '';
        }

        return trailingslashit($basedir) . 'wa-cms-chunks';
    }

    private static function protectChunkDir(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n", LOCK_EX);
        }
        $index = $dir . '/index.php';
        if (!is_file($index)) {
            @file_put_contents($index, "<?php // Silence is golden.\n", LOCK_EX);
        }
    }

    private static function chunkPath(string $ref, string $uploadId, int $index): string
    {
        return self::chunkDir() . '/' . $ref . '-' . $uploadId . '-' . $index . '.part';
    }

    private static function removeChunks(string $ref, string $uploadId, int $total): void
    {
        for ($index = 0; $index < $total; $index++) {
            $path = self::chunkPath($ref, $uploadId, $index);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    private static function stringList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $value
        )));
    }

    private static function idList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value), static fn (int $id): bool => $id > 0)));
    }
}
