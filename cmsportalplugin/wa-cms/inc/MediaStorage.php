<?php

declare(strict_types=1);

namespace WACMS;

final class MediaStorage
{
    public const BACKEND_FILESYSTEM = 'filesystem';
    public const BACKEND_LEGACY_DB = 'db_base64';

    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/3gpp' => '3gp',
        'video/3gp' => '3gp',
        'video/3gpp2' => '3g2',
    ];

    private static ?string $overrideBaseDir = null;

    /** Allow tests or CLI scripts to override the storage root explicitly. */
    public static function setBaseDir(?string $dir): void
    {
        self::$overrideBaseDir = $dir === null ? null : rtrim(str_replace('\\', '/', $dir), '/');
    }

    public static function baseDir(): string
    {
        if (self::$overrideBaseDir !== null && self::$overrideBaseDir !== '') {
            return self::$overrideBaseDir;
        }

        if (defined('WA_CMS_MEDIA_DIR') && trim((string) WA_CMS_MEDIA_DIR) !== '') {
            return rtrim(str_replace('\\', '/', trim((string) WA_CMS_MEDIA_DIR)), '/');
        }

        $envDir = getenv('WA_CMS_MEDIA_DIR');
        if (is_string($envDir) && trim($envDir) !== '') {
            return rtrim(str_replace('\\', '/', trim($envDir)), '/');
        }

        // Prefer a private directory outside the WordPress web root when writable.
        if (defined('ABSPATH')) {
            $parent = dirname(rtrim(str_replace('\\', '/', (string) ABSPATH), '/'));
            $outside = $parent . '/wa-cms-private-media';
            if ((is_dir($outside) && is_writable($outside)) || (!is_dir($outside) && is_dir($parent) && is_writable($parent))) {
                return $outside;
            }
        }

        if (function_exists('wp_upload_dir')) {
            $uploads = wp_upload_dir();
            $basedir = (string) ($uploads['basedir'] ?? '');
            if ($basedir !== '' && empty($uploads['error'])) {
                return rtrim(str_replace('\\', '/', $basedir), '/') . '/wa-cms-private-media';
            }
        }

        return rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/wa-cms-private-media';
    }

    public static function ensureBaseDir(): string
    {
        $base = self::baseDir();
        if (!is_dir($base)) {
            if (function_exists('wp_mkdir_p')) {
                wp_mkdir_p($base);
            } else {
                @mkdir($base, 0750, true);
            }
        }
        if (!is_dir($base)) {
            return '';
        }

        self::protectDir($base);

        return $base;
    }

    public static function protectDir(string $dir): void
    {
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
                LOCK_EX
            );
        }
        $index = $dir . '/index.php';
        if (!is_file($index)) {
            @file_put_contents($index, "<?php // Silence is golden.\n", LOCK_EX);
        }
    }

    public static function sanitizeRef(string $ref): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $ref) ?? '');

        return substr($clean, 0, 24);
    }

    public static function extensionForMime(string $mime): string
    {
        $mime = strtolower(trim($mime));

        return self::MIME_EXTENSIONS[$mime] ?? 'bin';
    }

    /**
     * Atomically persist raw binary bytes to private storage under `<base>/<ref>/<sha256>.<ext>`.
     *
     * @return array{ok: bool, storage_key?: string, storage_backend?: string, checksum?: string, file_size?: int, error?: string}
     */
    public static function putBytes(string $ref, string $binary, string $mime, ?string $expectedChecksum = null): array
    {
        $safeRef = self::sanitizeRef($ref);
        if ($safeRef === '' || $binary === '') {
            return ['ok' => false, 'error' => 'invalid ref or empty payload'];
        }

        $checksum = hash('sha256', $binary);
        if ($expectedChecksum !== null && $expectedChecksum !== '' && !hash_equals(strtolower($expectedChecksum), $checksum)) {
            return ['ok' => false, 'error' => 'checksum mismatch'];
        }

        $base = self::ensureBaseDir();
        if ($base === '') {
            return ['ok' => false, 'error' => 'storage directory unavailable'];
        }

        $sessionDir = $base . '/' . $safeRef;
        if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0750, true) && !is_dir($sessionDir)) {
            return ['ok' => false, 'error' => 'could not create session storage directory'];
        }
        self::protectDir($sessionDir);

        $ext = self::extensionForMime($mime);
        $storageKey = $safeRef . '/' . $checksum . '.' . $ext;
        $target = $sessionDir . '/' . $checksum . '.' . $ext;

        // Content-addressed dedup: if identical verified file already exists, reuse it.
        if (is_file($target) && @filesize($target) === strlen($binary)) {
            $existingHash = @hash_file('sha256', $target);
            if (is_string($existingHash) && hash_equals($checksum, $existingHash)) {
                return [
                    'ok' => true,
                    'storage_key' => $storageKey,
                    'storage_backend' => self::BACKEND_FILESYSTEM,
                    'checksum' => $checksum,
                    'file_size' => strlen($binary),
                ];
            }
        }

        $tmp = $target . '.tmp.' . bin2hex(random_bytes(6));
        $written = @file_put_contents($tmp, $binary, LOCK_EX);
        if ($written === false || $written !== strlen($binary)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'failed to write temporary media file'];
        }

        @chmod($tmp, 0640);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'failed to finalize media file'];
        }

        return [
            'ok' => true,
            'storage_key' => $storageKey,
            'storage_backend' => self::BACKEND_FILESYSTEM,
            'checksum' => $checksum,
            'file_size' => strlen($binary),
        ];
    }

    /**
     * Atomically stream a readable PHP resource into private storage while hashing incrementally.
     * Avoids loading large videos into PHP memory.
     *
     * @param resource $stream
     * @return array{ok: bool, storage_key?: string, storage_backend?: string, checksum?: string, file_size?: int, error?: string}
     */
    public static function putFromStream(string $ref, $stream, string $mime, ?string $expectedChecksum = null): array
    {
        $safeRef = self::sanitizeRef($ref);
        if ($safeRef === '' || !is_resource($stream)) {
            return ['ok' => false, 'error' => 'invalid ref or stream'];
        }

        $base = self::ensureBaseDir();
        if ($base === '') {
            return ['ok' => false, 'error' => 'storage directory unavailable'];
        }

        $sessionDir = $base . '/' . $safeRef;
        if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0750, true) && !is_dir($sessionDir)) {
            return ['ok' => false, 'error' => 'could not create session storage directory'];
        }
        self::protectDir($sessionDir);

        $tmp = $sessionDir . '/upload.tmp.' . bin2hex(random_bytes(8));
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            return ['ok' => false, 'error' => 'failed to open temp file for streaming'];
        }

        $ctx = hash_init('sha256');
        $bytes = 0;
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                fclose($out);
                @unlink($tmp);

                return ['ok' => false, 'error' => 'stream read error'];
            }
            if ($chunk === '') {
                continue;
            }
            hash_update($ctx, $chunk);
            $written = fwrite($out, $chunk);
            if ($written === false || $written !== strlen($chunk)) {
                fclose($out);
                @unlink($tmp);

                return ['ok' => false, 'error' => 'stream write error'];
            }
            $bytes += $written;
        }
        fflush($out);
        fclose($out);

        if ($bytes <= 0) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'empty stream'];
        }

        $checksum = hash_final($ctx);
        if ($expectedChecksum !== null && $expectedChecksum !== '' && !hash_equals(strtolower($expectedChecksum), $checksum)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'checksum mismatch'];
        }

        $ext = self::extensionForMime($mime);
        $storageKey = $safeRef . '/' . $checksum . '.' . $ext;
        $target = $sessionDir . '/' . $checksum . '.' . $ext;

        if (is_file($target) && @filesize($target) === $bytes) {
            $existingHash = @hash_file('sha256', $target);
            if (is_string($existingHash) && hash_equals($checksum, $existingHash)) {
                @unlink($tmp);

                return [
                    'ok' => true,
                    'storage_key' => $storageKey,
                    'storage_backend' => self::BACKEND_FILESYSTEM,
                    'checksum' => $checksum,
                    'file_size' => $bytes,
                ];
            }
        }

        @chmod($tmp, 0640);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);

            return ['ok' => false, 'error' => 'failed to finalize streamed media'];
        }

        return [
            'ok' => true,
            'storage_key' => $storageKey,
            'storage_backend' => self::BACKEND_FILESYSTEM,
            'checksum' => $checksum,
            'file_size' => $bytes,
        ];
    }

    /**
     * Resolve a storage key strictly inside baseDir() — rejects path traversal.
     */
    public static function resolvePath(string $storageKey): ?string
    {
        $key = str_replace('\\', '/', trim($storageKey));
        if ($key === '' || str_starts_with($key, '/') || str_contains($key, '..') || str_contains($key, "\0")) {
            return null;
        }
        if (preg_match('#^[A-Z0-9]{1,24}/[a-f0-9]{64}\.[a-z0-9]{2,5}$#', $key) !== 1) {
            return null;
        }

        $base = realpath(self::baseDir());
        if ($base === false) {
            return null;
        }
        $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $key);
        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }
        $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($real, $basePrefix)) {
            return null;
        }

        return $real;
    }

    /** Backward-compatible raw byte reader (filesystem first, legacy DB base64 fallback). */
    public static function readBytes(array $row): ?string
    {
        $storageKey = (string) ($row['storage_key'] ?? '');
        if ($storageKey !== '') {
            $path = self::resolvePath($storageKey);
            if ($path !== null && is_file($path)) {
                $bytes = @file_get_contents($path);
                if (is_string($bytes) && $bytes !== '') {
                    return $bytes;
                }
            }
        }

        $payload = (string) ($row['payload'] ?? '');
        if ($payload !== '') {
            $decoded = base64_decode($payload, true);

            return is_string($decoded) && $decoded !== '' ? $decoded : null;
        }

        return null;
    }

    /** Backward-compatible base64 reader (filesystem first, legacy DB base64 fallback). */
    public static function readBase64(array $row): string
    {
        $storageKey = (string) ($row['storage_key'] ?? '');
        if ($storageKey !== '') {
            $path = self::resolvePath($storageKey);
            if ($path !== null && is_file($path)) {
                $bytes = @file_get_contents($path);
                if (is_string($bytes) && $bytes !== '') {
                    return base64_encode($bytes);
                }
            }
        }

        return (string) ($row['payload'] ?? '');
    }

    /** @return resource|null */
    public static function openStream(array $row)
    {
        $storageKey = (string) ($row['storage_key'] ?? '');
        if ($storageKey !== '') {
            $path = self::resolvePath($storageKey);
            if ($path !== null && is_file($path)) {
                $handle = @fopen($path, 'rb');
                if (is_resource($handle)) {
                    return $handle;
                }
            }
        }

        $bytes = self::readBytes($row);
        if ($bytes === null) {
            return null;
        }
        $stream = fopen('php://temp', 'r+b');
        if (!is_resource($stream)) {
            return null;
        }
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public static function verifyIntegrity(array $row): bool
    {
        $storageKey = (string) ($row['storage_key'] ?? '');
        if ($storageKey === '') {
            return false;
        }
        $path = self::resolvePath($storageKey);
        if ($path === null || !is_file($path)) {
            return false;
        }
        $expected = strtolower(trim((string) ($row['checksum'] ?? '')));
        if ($expected === '') {
            return true;
        }
        $actual = @hash_file('sha256', $path);

        return is_string($actual) && hash_equals($expected, strtolower($actual));
    }

    public static function deleteFile(string $storageKey): bool
    {
        $path = self::resolvePath($storageKey);
        if ($path === null || !is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    /**
     * Migrate a single legacy base64 DB media row to private filesystem storage.
     * Safe & idempotent: verifies SHA-256 on disk before updating DB metadata.
     *
     * @return array{status: string, storage_key?: string, bytes_before: int, bytes_after: int, verified: bool, error?: string}
     */
    public static function migrateLegacyRow(array $row, bool $dryRun = true, bool $clearPayload = false): array
    {
        $id = (int) ($row['id'] ?? 0);
        $ref = (string) ($row['ref'] ?? '');
        $payload = (string) ($row['payload'] ?? '');
        $existingKey = (string) ($row['storage_key'] ?? '');
        $bytesBefore = strlen($payload);

        if ($existingKey !== '' && self::verifyIntegrity($row)) {
            return [
                'status' => 'skipped',
                'storage_key' => $existingKey,
                'bytes_before' => $bytesBefore,
                'bytes_after' => (int) ($row['file_size'] ?? 0),
                'verified' => true,
            ];
        }

        if ($payload === '') {
            return [
                'status' => 'skipped',
                'bytes_before' => 0,
                'bytes_after' => 0,
                'verified' => false,
            ];
        }

        $binary = base64_decode($payload, true);
        if (!is_string($binary) || $binary === '') {
            return [
                'status' => 'failed',
                'bytes_before' => $bytesBefore,
                'bytes_after' => 0,
                'verified' => false,
                'error' => 'invalid legacy base64 payload',
            ];
        }

        if ($dryRun) {
            return [
                'status' => 'would_migrate',
                'bytes_before' => $bytesBefore,
                'bytes_after' => strlen($binary),
                'verified' => false,
            ];
        }

        $stored = self::putBytes($ref, $binary, (string) ($row['mime'] ?? 'application/octet-stream'));
        if (($stored['ok'] ?? false) !== true) {
            return [
                'status' => 'failed',
                'bytes_before' => $bytesBefore,
                'bytes_after' => 0,
                'verified' => false,
                'error' => (string) ($stored['error'] ?? 'write failed'),
            ];
        }

        $verifyRow = [
            'storage_key' => $stored['storage_key'],
            'checksum' => $stored['checksum'],
        ];
        if (!self::verifyIntegrity($verifyRow)) {
            self::deleteFile((string) $stored['storage_key']);

            return [
                'status' => 'failed',
                'bytes_before' => $bytesBefore,
                'bytes_after' => 0,
                'verified' => false,
                'error' => 'post-write checksum verification failed',
            ];
        }

        if ($id > 0 && class_exists(Database::class) && isset($GLOBALS['wpdb'])) {
            $update = [
                'storage_backend' => self::BACKEND_FILESYSTEM,
                'storage_key' => $stored['storage_key'],
                'file_size' => (int) $stored['file_size'],
                'checksum' => $stored['checksum'],
            ];
            if ($clearPayload) {
                $update['payload'] = '';
            }
            Database::updateMedia($ref, $id, $update);
        }

        return [
            'status' => 'migrated',
            'storage_key' => $stored['storage_key'],
            'bytes_before' => $bytesBefore,
            'bytes_after' => (int) $stored['file_size'],
            'verified' => true,
        ];
    }

    /**
     * Batch-migrate legacy base64 rows and return a structured migration report.
     *
     * @return array{dry_run: bool, discovered: int, migrated: int, skipped: int, failed: int, checksums_verified: int, bytes_before: int, bytes_after: int, errors: array<int, string>}
     */
    public static function migrateBatch(int $limit = 100, bool $dryRun = true, bool $clearPayload = false): array
    {
        global $wpdb;

        $table = Database::mediaTable();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, ref, type, name, mime, checksum, payload, storage_backend, storage_key, file_size
                 FROM {$table}
                 WHERE payload <> '' AND (storage_key = '' OR storage_key IS NULL)
                 ORDER BY id ASC
                 LIMIT %d",
                max(1, $limit)
            ),
            ARRAY_A
        );
        $rows = is_array($rows) ? $rows : [];

        $report = [
            'dry_run' => $dryRun,
            'discovered' => count($rows),
            'migrated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'checksums_verified' => 0,
            'bytes_before' => 0,
            'bytes_after' => 0,
            'errors' => [],
        ];

        foreach ($rows as $row) {
            $result = self::migrateLegacyRow($row, $dryRun, $clearPayload);
            $report['bytes_before'] += (int) ($result['bytes_before'] ?? 0);
            $report['bytes_after'] += (int) ($result['bytes_after'] ?? 0);
            if (!empty($result['verified'])) {
                $report['checksums_verified']++;
            }
            match ($result['status']) {
                'migrated' => $report['migrated']++,
                'skipped', 'would_migrate' => $report['skipped']++,
                default => ($report['failed']++ && ($report['errors'][] = '#' . (int) ($row['id'] ?? 0) . ': ' . ($result['error'] ?? 'error'))),
            };
        }

        return $report;
    }
}
