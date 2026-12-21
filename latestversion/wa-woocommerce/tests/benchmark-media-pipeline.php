<?php

declare(strict_types=1);

// Reproducible LOCAL/MOCKED storage benchmark comparing legacy base64-in-DB sizing
// vs private filesystem storage (MediaStorage). No live Meta/WP calls are made.

require_once __DIR__ . '/../../../cmsportalplugin/wa-cms/inc/MediaStorage.php';

use WACMS\MediaStorage;

$scenarios = [
    ['label' => '1 image (250 KB)', 'images' => 1, 'videos' => 0],
    ['label' => '10 images (250 KB each)', 'images' => 10, 'videos' => 0],
    ['label' => '20 images (250 KB each)', 'images' => 20, 'videos' => 0],
    ['label' => '50 images (250 KB each)', 'images' => 50, 'videos' => 0],
    ['label' => '50 images + 3 videos (2 MB each)', 'images' => 50, 'videos' => 3],
];

$imageSize = 250 * 1024;
$videoSize = 2 * 1024 * 1024;
$results = [];

foreach ($scenarios as $idx => $scenario) {
    $tmpRoot = sys_get_temp_dir() . '/wa-cms-bench-' . $idx . '-' . bin2hex(random_bytes(3));
    MediaStorage::setBaseDir($tmpRoot);
    $ref = 'BENCH00' . ($idx + 1);

    $rawTotal = 0;
    $legacyB64Total = 0;
    $tWriteStart = microtime(true);
    $keys = [];

    for ($i = 0; $i < $scenario['images']; $i++) {
        $bytes = "\xFF\xD8\xFF\xE0" . pack('N', $i) . str_repeat('I', $imageSize - 8);
        $rawTotal += strlen($bytes);
        $legacyB64Total += strlen(base64_encode($bytes));
        $stored = MediaStorage::putBytes($ref, $bytes, 'image/jpeg');
        $keys[] = $stored['storage_key'];
    }

    for ($v = 0; $v < $scenario['videos']; $v++) {
        $bytes = "\x00\x00\x00\x18ftypmp42" . pack('N', $v) . str_repeat('V', $videoSize - 16);
        $rawTotal += strlen($bytes);
        $legacyB64Total += strlen(base64_encode($bytes));
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $stored = MediaStorage::putFromStream($ref, $stream, 'video/mp4');
        fclose($stream);
        $keys[] = $stored['storage_key'];
    }
    $writeMs = (int) round((microtime(true) - $tWriteStart) * 1000);

    $tReadStart = microtime(true);
    foreach ($keys as $key) {
        $s = MediaStorage::openStream(['storage_key' => $key, 'payload' => '']);
        if (is_resource($s)) {
            while (!feof($s)) {
                fread($s, 65536);
            }
            fclose($s);
        }
    }
    $readMs = (int) round((microtime(true) - $tReadStart) * 1000);

    $savingsPct = $legacyB64Total > 0 ? round((1 - ($rawTotal / $legacyB64Total)) * 100, 1) : 0.0;

    $results[] = [
        'scenario' => $scenario['label'],
        'raw_mb' => round($rawTotal / (1024 * 1024), 2),
        'legacy_base64_mb' => round($legacyB64Total / (1024 * 1024), 2),
        'storage_savings_pct' => $savingsPct,
        'fs_write_ms' => $writeMs,
        'fs_stream_read_ms' => $readMs,
        'peak_memory_mb' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
    ];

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
}

echo json_encode([
    'mode' => 'local_synthetic_benchmark',
    'note' => 'Measures local filesystem I/O, base64 expansion savings, and PHP peak memory. Does not include live Meta/AI/WordPress network latency.',
    'php' => PHP_VERSION,
    'results' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
