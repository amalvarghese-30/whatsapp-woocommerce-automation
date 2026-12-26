<?php

declare(strict_types=1);

/**
 * Password-protected HTTPS reverse proxy for the private MilesWeb WA Bridge
 * daemon running on http://127.0.0.1:3400.
 *
 * Reads DASHBOARD_PASSWORD from ~/wa-staging/wa-bridge/.env (outside webroot).
 */

$basePrefix = '/bridge';
$bridgeOrigin = 'http://127.0.0.1:3400';
$envFile = dirname(__DIR__, 5) . '/wa-bridge/.env';

$dashboardPassword = '';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        if (trim($k) === 'DASHBOARD_PASSWORD') {
            $dashboardPassword = trim($v, " \t\n\r\0\x0B\"'");
            break;
        }
    }
}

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

// Fail closed if DASHBOARD_PASSWORD is not configured
if ($dashboardPassword === '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'WA Bridge dashboard password is not configured.';
    exit;
}

session_name('wa_bridge_sess');
session_set_cookie_params([
    'lifetime' => 86400 * 7,
    'path' => $basePrefix . '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

if ($subPath === '/logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . $basePrefix . '/', true, 302);
    exit;
}

$loginError = '';
if ($subPath === '/' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['password'])) {
    $sent = (string) $_POST['password'];
    if (hash_equals($dashboardPassword, $sent)) {
        session_regenerate_id(true);
        $_SESSION['wa_bridge_auth'] = true;
        header('Location: ' . $basePrefix . '/', true, 302);
        exit;
    }
    $loginError = 'Incorrect password.';
}

if (empty($_SESSION['wa_bridge_auth'])) {
    if (str_starts_with($subPath, '/api/')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"Unauthorized"}';
        exit;
    }
    http_response_code(401);
    header('Content-Type: text/html; charset=utf-8');
    $errHtml = $loginError !== '' ? '<p class="err">' . htmlspecialchars($loginError, ENT_QUOTES) . '</p>' : '';
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Sign in — WA Bridge</title>
  <style>
    :root { color-scheme: light dark; }
    * { box-sizing: border-box; }
    body {
      margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px;
      font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display", "Segoe UI", sans-serif;
      background: #f5f5f7; color: #1d1d1f;
    }
    @media (prefers-color-scheme: dark) {
      body { background: #0b0b0f; color: #f5f5f7; }
      .card { background: #1c1c20 !important; border-color: rgba(255,255,255,0.12) !important; }
      input { background: #26262c !important; color: #f5f5f7 !important; border-color: rgba(255,255,255,0.18) !important; }
    }
    .card {
      width: 100%; max-width: 380px; background: #fff; border: 1px solid rgba(0,0,0,0.08);
      border-radius: 20px; padding: 28px; box-shadow: 0 18px 48px rgba(0,0,0,0.08); text-align: center;
    }
    .icon {
      width: 48px; height: 48px; border-radius: 14px; margin: 0 auto 14px;
      background: linear-gradient(135deg, #34c759, #0071e3); color: #fff;
      display: grid; place-items: center; font-weight: 700; font-size: 20px;
    }
    h1 { margin: 0 0 6px; font-size: 20px; letter-spacing: -0.02em; }
    p.sub { margin: 0 0 20px; color: #6e6e73; font-size: 13px; }
    input {
      width: 100%; padding: 11px 14px; border-radius: 12px; border: 1px solid rgba(0,0,0,0.16);
      font-size: 14px; outline: none; margin-bottom: 12px;
    }
    input:focus { border-color: #0071e3; box-shadow: 0 0 0 3px rgba(0,113,227,0.18); }
    button {
      width: 100%; padding: 11px 16px; border: none; border-radius: 999px;
      background: #0071e3; color: #fff; font-size: 14px; font-weight: 600; cursor: pointer;
    }
    .err { color: #ff3b30; font-size: 13px; margin: 0 0 12px; }
  </style>
</head>
<body>
  <form class="card" method="post" action="/bridge/">
    <div class="icon">W</div>
    <h1>WA Bridge</h1>
    <p class="sub">Enter your dashboard password to continue.</p>
    {$errHtml}
    <input type="password" name="password" placeholder="Password" required autofocus />
    <button type="submit">Unlock Console</button>
  </form>
</body>
</html>
HTML;
    exit;
}

// Release session lock before proxying (CRITICAL for SSE /api/events!)
session_write_close();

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
