<?php

declare(strict_types=1);

// Safe CLI migration tool: converts legacy base64 rows in wa_cms_media.payload
// to private filesystem storage via WACMS\MediaStorage.
//
// Usage:
//   php cmsportalplugin/wa-cms/bin/migrate-media.php --wp-load=/path/to/wp-load.php
//   php cmsportalplugin/wa-cms/bin/migrate-media.php --wp-load=/path/to/wp-load.php --apply --limit=100
//   php cmsportalplugin/wa-cms/bin/migrate-media.php --wp-load=/path/to/wp-load.php --apply --clear-payload --limit=100
//
// Defaults to DRY-RUN and never clears legacy payload unless --clear-payload is passed.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$args = array_slice($argv ?? [], 1);
$wpLoad = '';
$limit = 100;
$apply = in_array('--apply', $args, true);
$clearPayload = in_array('--clear-payload', $args, true);

foreach ($args as $arg) {
    if (str_starts_with($arg, '--wp-load=')) {
        $wpLoad = substr($arg, 10);
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = max(1, (int) substr($arg, 8));
    }
}

if ($wpLoad === '' || !is_file($wpLoad)) {
    fwrite(STDERR, "Missing or invalid --wp-load=/path/to/wp-load.php\n");
    exit(1);
}

require_once $wpLoad;

if (!class_exists(\WACMS\MediaStorage::class)) {
    fwrite(STDERR, "WACMS plugin is not loaded.\n");
    exit(1);
}

\WACMS\Database::migrate();
$report = \WACMS\MediaStorage::migrateBatch($limit, !$apply, $clearPayload);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(($report['failed'] ?? 0) > 0 ? 1 : 0);
