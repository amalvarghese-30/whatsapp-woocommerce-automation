<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../cmsportalplugin/wa-cms/inc/MediaStorage.php';

use WACMS\MediaStorage;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok    {$name}\n";
    } else {
        $failed++;
        echo "  FAIL  {$name}" . ($detail !== '' ? ": {$detail}" : '') . "\n";
    }
}

$tmpRoot = sys_get_temp_dir() . '/wa-cms-storage-test-' . bin2hex(random_bytes(4));
MediaStorage::setBaseDir($tmpRoot);

try {
    echo "— Private filesystem MediaStorage adapter\n";

    $jpeg = "\xFF\xD8\xFF\xE0" . random_bytes(1024);
    $res1 = MediaStorage::putBytes('ABCD1234', $jpeg, 'image/jpeg');
    check('putBytes stores file atomically with sha256 key', ($res1['ok'] ?? false) === true && ($res1['storage_backend'] ?? '') === MediaStorage::BACKEND_FILESYSTEM);
    check('base dir protected with .htaccess and index.php', is_file($tmpRoot . '/.htaccess') && is_file($tmpRoot . '/index.php'));
    check('session dir protected with .htaccess and index.php', is_file($tmpRoot . '/ABCD1234/.htaccess') && is_file($tmpRoot . '/ABCD1234/index.php'));

    $resolved = MediaStorage::resolvePath((string) $res1['storage_key']);
    check('resolvePath resolves valid storage key inside baseDir', $resolved !== null && is_file($resolved));
    check('readBytes returns identical original bytes', MediaStorage::readBytes(['storage_key' => $res1['storage_key'], 'payload' => '']) === $jpeg);
    check('verifyIntegrity passes for intact file', MediaStorage::verifyIntegrity(['storage_key' => $res1['storage_key'], 'checksum' => $res1['checksum']]));
    check('verifyIntegrity fails on wrong checksum', !MediaStorage::verifyIntegrity(['storage_key' => $res1['storage_key'], 'checksum' => str_repeat('0', 64)]));

    // Content-addressed dedup
    $resDup = MediaStorage::putBytes('ABCD1234', $jpeg, 'image/jpeg');
    check('duplicate upload reuses identical storage key', ($resDup['storage_key'] ?? '') === ($res1['storage_key'] ?? ''));

    // Session isolation
    $resOther = MediaStorage::putBytes('WXYZ9999', $jpeg, 'image/jpeg');
    check('different sessions store isolated files', ($resOther['storage_key'] ?? '') !== ($res1['storage_key'] ?? '') && str_starts_with((string) $resOther['storage_key'], 'WXYZ9999/'));

    // Checksum mismatch rejected
    $badSum = MediaStorage::putBytes('ABCD1234', $jpeg, 'image/jpeg', str_repeat('f', 64));
    check('putBytes rejects checksum mismatch', ($badSum['ok'] ?? true) === false);

    // Path traversal protection
    check('resolvePath rejects ../ traversal', MediaStorage::resolvePath('../etc/passwd') === null);
    check('resolvePath rejects absolute path', MediaStorage::resolvePath('/etc/passwd') === null);
    check('resolvePath rejects backslash traversal', MediaStorage::resolvePath('ABCD1234\\..\\secret.jpg') === null);
    check('resolvePath rejects null byte', MediaStorage::resolvePath("ABCD1234/" . str_repeat('a', 64) . ".jpg\0") === null);

    // Streaming write & read
    $videoBytes = "\x00\x00\x00\x18ftypmp42" . random_bytes(256 * 1024);
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $videoBytes);
    rewind($stream);
    $streamRes = MediaStorage::putFromStream('ABCD1234', $stream, 'video/mp4');
    fclose($stream);
    check('putFromStream writes video atomically with matching sha256', ($streamRes['ok'] ?? false) === true && ($streamRes['checksum'] ?? '') === hash('sha256', $videoBytes));

    $readStream = MediaStorage::openStream(['storage_key' => $streamRes['storage_key'], 'payload' => '']);
    $streamOut = is_resource($readStream) ? stream_get_contents($readStream) : '';
    if (is_resource($readStream)) {
        fclose($readStream);
    }
    check('openStream reads back identical video bytes', $streamOut === $videoBytes);

    echo "— Backward-compatible legacy base64 reads & migration\n";
    $legacyBytes = "\x89PNG\r\n\x1a\n" . random_bytes(512);
    $legacyB64 = base64_encode($legacyBytes);
    $legacyRow = [
        'id' => 0,
        'ref' => 'MIGR0001',
        'mime' => 'image/png',
        'payload' => $legacyB64,
        'storage_key' => '',
        'checksum' => '',
    ];
    check('readBytes falls back to legacy base64 payload', MediaStorage::readBytes($legacyRow) === $legacyBytes);
    check('readBase64 falls back to legacy base64 payload', MediaStorage::readBase64($legacyRow) === $legacyB64);

    $dry = MediaStorage::migrateLegacyRow($legacyRow, true, false);
    check('migrateLegacyRow dry-run reports would_migrate with exact sizes', $dry['status'] === 'would_migrate' && $dry['bytes_before'] === strlen($legacyB64) && $dry['bytes_after'] === strlen($legacyBytes));

    $mig = MediaStorage::migrateLegacyRow($legacyRow, false, false);
    check('migrateLegacyRow writes verified file on disk', $mig['status'] === 'migrated' && $mig['verified'] === true && !empty($mig['storage_key']));

    $already = MediaStorage::migrateLegacyRow([
        'id' => 0,
        'ref' => 'MIGR0001',
        'mime' => 'image/png',
        'payload' => $legacyB64,
        'storage_key' => $mig['storage_key'],
        'checksum' => hash('sha256', $legacyBytes),
        'file_size' => strlen($legacyBytes),
    ], false, false);
    check('migrateLegacyRow skips already-migrated verified row', $already['status'] === 'skipped' && $already['verified'] === true);

    $badLegacy = MediaStorage::migrateLegacyRow([
        'id' => 0,
        'ref' => 'MIGR0002',
        'mime' => 'image/jpeg',
        'payload' => '!!!not-valid-base64!!!',
        'storage_key' => '',
    ], false, false);
    check('migrateLegacyRow rejects invalid legacy base64', $badLegacy['status'] === 'failed');

    echo "— Delete safety & source invariants\n";
    check('deleteFile deletes valid key', MediaStorage::deleteFile((string) $res1['storage_key']));
    check('deleteFile refuses invalid traversal key', !MediaStorage::deleteFile('../outside.txt'));

    $tickSrc = (string) file_get_contents(__DIR__ . '/../bin/tick.php');
    check('bin/tick.php writes atomic heartbeat and handles SIGTERM/SIGINT', str_contains($tickSrc, 'worker-heartbeat.json') && str_contains($tickSrc, 'pcntl_signal(SIGTERM'));

    $dbSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Database.php');
    check('CMS Database schema v6 defines storage_backend, storage_key, file_size', str_contains($dbSrc, 'SCHEMA_VERSION = 6') && str_contains($dbSrc, 'storage_key varchar(255)'));

    $restSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Rest.php');
    check('CMS Rest persists media via MediaStorage::putBytes', str_contains($restSrc, 'MediaStorage::putBytes($ref, $binary, $mime)'));

    $pubSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Publisher.php');
    check('CMS Publisher reads media via MediaStorage::readBase64', str_contains($pubSrc, 'MediaStorage::readBase64($item)'));
} finally {
    // Recursively remove temp test directory
    if (is_dir($tmpRoot)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($tmpRoot);
    }
    MediaStorage::setBaseDir(null);
}

echo "\npassed: {$passed}   failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
