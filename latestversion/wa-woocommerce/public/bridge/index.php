<?php

declare(strict_types=1);

/**
 * Public HTTPS reverse proxy for the MilesWeb WA Bridge daemon
 * running on http://127.0.0.1:3400.
 *
 * Secrets (CMS_TOKEN, AI_GATEWAY_KEY, TELEGRAM_BOT_TOKEN) stay strictly
 * server-side in ~/wa-staging/wa-bridge/.env and are never returned to clients.
 */

$basePrefix = '/bridge';
$bridgeOrigin = 'http://127.0.0.1:3400';

$reqPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/bridge/'), PHP_URL_PATH) ?: '/bridge/';

// Ensure trailing slash on bare /bridge so relative asset paths resolve cleanly
if ($reqPath === $basePrefix) {
    header('Location: ' . $basePrefix . '/', true, 302);
    exit;
}

$subPath = str_starts_with($reqPath, $basePrefix)
    ? substr($reqPath, strlen($basePrefix))
    : '/';
if ($subPath === '' || $subPath === false) {
    $subPath = '/';
}

$query = (string) ($_SERVER['QUERY_STRING'] ?? '');
$targetUrl = $bridgeOrigin . $subPath . ($query !== '' ? '?' . $query : '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$isSse = $subPath === '/api/events';

$ch = curl_init($targetUrl);
$headers = [];
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $headers[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
}

curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => $isSse ? 0 : 30,
]);

if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents('php://input'));
}

if ($isSse) {
    @ini_set('output_buffering', 'off');
    @ini_set('zlib.output_compression', '0');
    set_time_limit(0);
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    ob_implicit_flush(true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk): int {
        echo $chunk;
        @flush();
        return connection_aborted() ? 0 : strlen($chunk);
    });
    curl_exec($ch);
    curl_close($ch);
    exit;
}

curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HEADER, true);
$raw = curl_exec($ch);
if ($raw === false) {
    $err = curl_error($ch);
    curl_close($ch);
    http_response_code(502);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'WA Bridge daemon offline: ' . $err]);
    exit;
}

$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$rawHeaders = substr($raw, 0, $headerSize);
$body = substr($raw, $headerSize);
curl_close($ch);

http_response_code($status);
foreach (explode("\r\n", $rawHeaders) as $h) {
    if (stripos($h, 'Content-Type:') === 0 || stripos($h, 'Cache-Control:') === 0) {
        header($h);
    }
}
echo $body;
