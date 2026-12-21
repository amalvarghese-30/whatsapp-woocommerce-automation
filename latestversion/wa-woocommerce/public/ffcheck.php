<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'forbidden']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$root = dirname(__DIR__);
$bin = $root . '/bin';
$binary = $bin . '/ffmpeg';

$candidates = [
    '/usr/bin/ffmpeg',
    '/bin/ffmpeg',
    '/usr/local/bin/ffmpeg',
    '/opt/ffmpeg/bin/ffmpeg',
    '/usr/local/cpanel/3rdparty/bin/ffmpeg',
    '/usr/local/cpanel/bin/ffmpeg',
    '/opt/cpanel/ffmpeg/bin/ffmpeg',
    '/usr/local/ffmpeg/bin/ffmpeg',
    $binary,
];

$pathDirs = array_filter(explode(':', (string) getenv('PATH')));
foreach ($pathDirs as $dir) {
    $candidates[] = rtrim($dir, '/') . '/ffmpeg';
}
$candidates = array_values(array_unique($candidates));

$found = [];
$versions = [];
foreach ($candidates as $path) {
    if (!@is_file($path) || !@is_executable($path)) {
        continue;
    }
    $found[] = $path;
    if (function_exists('exec') && function_exists('escapeshellarg')) {
        $lines = [];
        $status = 0;
        @exec(escapeshellarg($path) . ' -version 2>&1', $lines, $status);
        $versions[$path] = $lines[0] ?? '';
    }
}

$envFfmpeg = null;
$envFile = $root . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^FFMPEG_PATH\s*=\s*(.*)$/', $line, $match) === 1) {
            $envFfmpeg = trim($match[1], " \t\"'");
        }
    }
}

$result = [
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'os' => PHP_OS_FAMILY,
    'arch' => php_uname('m'),
    'kernel' => php_uname('r'),
    'project_root' => $root,
    'bin_dir' => $bin,
    'bin_writable' => is_dir($bin) ? is_writable($bin) : null,
    'suggested_ffmpeg_path' => $binary,
    'env_ffmpeg_path' => $envFfmpeg,
    'local_ffmpeg' => [
        'exists' => is_file($binary),
        'executable' => is_executable($binary),
        'size' => is_file($binary) ? (int) filesize($binary) : null,
    ],
    'path' => (string) getenv('PATH'),
    'open_basedir' => (string) ini_get('open_basedir'),
    'disable_functions' => (string) ini_get('disable_functions'),
    'proc_open' => function_exists('proc_open'),
    'exec' => function_exists('exec'),
    'shell_exec' => function_exists('shell_exec'),
    'found' => $found,
    'versions' => $versions,
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
