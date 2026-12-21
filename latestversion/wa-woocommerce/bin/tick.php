<?php

declare(strict_types=1);

// Production-ready independent CLI worker for cron / supervisor.
// Usage:
//   php bin/tick.php            (process due jobs and inbox entries)
//   php bin/tick.php --force    (force-analyze collecting conversations with media)
//   php bin/tick.php --loop=2   (run continuously, polling every 2 seconds)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

use App\AI\Analyzer;
use App\Cms\CmsClient;
use App\State\Conversation;
use App\State\JsonStore;
use App\Support\Logger;
use App\Util\ImageProcessor;
use App\Util\VideoProcessor;
use App\Webhook\Handler;
use App\WhatsApp\Client;
use App\Woo\CategoryService;
use App\Woo\ProductService;
use Dotenv\Dotenv;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (is_file($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

function cli_env(string $key, string $default = ''): string
{
    foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)] as $value) {
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    return $default;
}

$env = static fn (string $key, string $default = ''): string => cli_env($key, $default);

Logger::registerSecrets([
    $env('META_ACCESS_TOKEN'),
    $env('META_APP_SECRET'),
    $env('OPENAI_API_KEY'),
    $env('GEMINI_API_KEY'),
    $env('WOOREST_KEY'),
    $env('WOOREST_SECRET'),
    $env('WOOREST_WP_APP_PASSWORD'),
    $env('CMS_TOKEN'),
    $env('TICK_TOKEN'),
]);

$store = new JsonStore($root . '/var');
$sessionHours = (int) $env('SESSION_TTL_HOURS', '24');
$logger = new Logger($root . '/var/logs', $env('ENABLE_LOGS', 'true') !== 'false', (int) $env('LOG_RETENTION_DAYS', '30'));

$whatsapp = new Client(
    $env('META_ACCESS_TOKEN'),
    $env('META_PHONE_NUMBER_ID')
);

$products = new ProductService(
    $env('WOOREST_URL'),
    $env('WOOREST_KEY'),
    $env('WOOREST_SECRET'),
    $env('WOOREST_WP_USER'),
    $env('WOOREST_WP_APP_PASSWORD'),
    $env('WOOREST_REST_STYLE', 'auto')
);

$categoryService = new CategoryService(
    $products,
    $root . '/var/cache/categories.json',
    (int) $env('CATEGORY_CACHE_TTL', '900'),
    $env('ALLOW_CATEGORY_CREATE', 'false') === 'true'
);

$provider = strtolower(trim($env('AI_PROVIDER', 'openai')));
$apiKey = match ($provider) {
    'gemini' => $env('GEMINI_API_KEY'),
    'gateway' => $env('GATEWAY_API_KEY'),
    default => $env('OPENAI_API_KEY'),
};
$model = match ($provider) {
    'gemini' => $env('GEMINI_MODEL', 'gemini-2.0-flash'),
    'gateway' => $env('GATEWAY_MODEL', 'gateway'),
    default => $env('OPENAI_MODEL', 'gpt-4o-mini'),
};
$fallbackList = match ($provider) {
    'gemini' => $env('GEMINI_MODEL_FALLBACKS'),
    'gateway' => $env('GATEWAY_MODEL_FALLBACKS'),
    default => $env('OPENAI_MODEL_FALLBACKS'),
};
$fallbacks = array_values(array_filter(array_map('trim', explode(',', $fallbackList)), static fn (string $m): bool => $m !== ''));

$cmsUrl = $env('CMS_URL');
$cmsToken = $env('CMS_TOKEN');
$cms = $cmsUrl !== '' && $cmsToken !== '' ? new CmsClient($cmsUrl, $cmsToken) : null;

$handler = new Handler(
    $whatsapp,
    new Conversation($store, $sessionHours * 3600),
    $store,
    new Analyzer($apiKey, $model, $provider, $fallbacks, $env('AI_SYSTEM_PROMPT', ''), $env('GATEWAY_API_URL', '')),
    $products,
    $categoryService,
    new ImageProcessor((int) $env('IMAGE_MAX_DIMENSION', '1600'), (int) $env('IMAGE_QUALITY', '85')),
    $logger,
    [
        'max_images' => (int) $env('MAX_IMAGES', '0'),
        'max_image_bytes' => (int) $env('MAX_IMAGE_BYTES', (string) (8 * 1024 * 1024)),
        'max_videos' => (int) $env('MAX_VIDEOS', '0'),
        'max_video_bytes' => (int) $env('MAX_VIDEO_BYTES', (string) (16 * 1024 * 1024)),
        'require_price' => $env('REQUIRE_PRICE', 'true') === 'true',
        'enable_publish' => $env('ENABLE_PUBLISH', 'true') === 'true',
        'session_hours' => $sessionHours,
        'auto_analyze_enabled' => $env('AUTO_ANALYZE_ENABLED', 'false') === 'true',
        'auto_analyze_seconds' => (int) $env('AUTO_ANALYZE_SECONDS', '15'),
        'auto_analyze_inline' => $env('AUTO_ANALYZE_INLINE', 'true') === 'true',
        'auto_analyze_max_wait' => (int) $env('AUTO_ANALYZE_MAX_WAIT', '20'),
        'ack_debounce_seconds' => (int) $env('ACK_DEBOUNCE_SECONDS', '2'),
        'processing_notice_seconds' => (int) $env('PROCESSING_NOTICE_SECONDS', '30'),
        'publish_confirm' => $env('PUBLISH_CONFIRM', 'false') === 'true',
        'allow_currency_mismatch' => $env('ALLOW_CURRENCY_MISMATCH', 'false') === 'true',
        'picker_url' => $env('APP_URL'),
        'picker_secret' => $env('PICKER_SECRET', $env('META_APP_SECRET')),
        'picker_ttl' => max(5, (int) $env('PICKER_TTL_MINUTES', '60')) * 60,
        'category_roots' => array_values(array_filter(array_map('trim', explode(',', $env('CATEGORY_ROOTS', 'Bags,Electronics,Men,Women,Designer'))))),
        'category_quick' => array_values(array_filter(array_map('trim', explode(',', $env('CATEGORY_QUICK', "Men's Shoes,Crocs,Flip - Flop,Mens Watches,Mens Sunglasses,Men's Frames,Pens,Ladies Watches,Ladies Sunglasses,Women's Frames,Designer Watch,Dress,Hand Bag"))))),
        'media_dir' => $root . '/var/media',
        'cms_mode' => $env('CMS_MODE', 'false') === 'true',
        'ingestion_enabled' => $env('INGESTION_ENABLED', 'true') === 'true',
        'ingestion_async' => true,
        'cms_media_concurrency' => (int) $env('CMS_MEDIA_CONCURRENCY', '3'),
        'ingestion_max_retries' => (int) $env('INGESTION_MAX_RETRIES', '8'),
        'free_sender_on_analysis' => $env('FREE_SENDER_ON_ANALYSIS', 'true') === 'true',
        'margin_mode' => $env('MARGIN_MODE', 'false') === 'true',
        'cms_url' => $cmsUrl,
        'cms_token' => $cmsToken,
    ],
    new VideoProcessor(
        $env('FFMPEG_PATH', 'ffmpeg'),
        (int) $env('VIDEO_FRAMES', '3'),
        1024
    ),
    $cms
);

$args = array_slice($argv ?? [], 1);
$force = in_array('--force', $args, true);
$loopSeconds = 0;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--loop=')) {
        $loopSeconds = max(1, (int) substr($arg, 7));
    }
}

$heartbeatFile = $root . '/var/worker-heartbeat.json';
$lockFile = $root . '/var/worker.lock';
if (!is_dir($root . '/var')) {
    @mkdir($root . '/var', 0750, true);
}
$lockHandle = @fopen($lockFile, 'c+');
if (!is_resource($lockHandle) || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo json_encode(['ok' => true, 'skipped' => 'already_running', 'time' => date(DATE_ATOM)]) . PHP_EOL;
    exit(0);
}
register_shutdown_function(static function () use ($lockHandle): void {
    if (is_resource($lockHandle)) {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
});

$writeHeartbeat = static function (int $processed, string $state = 'running') use ($heartbeatFile): void {
    $tmp = $heartbeatFile . '.tmp';
    $data = [
        'pid' => getmypid(),
        'state' => $state,
        'processed_last' => $processed,
        'memory_bytes' => memory_get_usage(true),
        'peak_memory_bytes' => memory_get_peak_usage(true),
        'updated_at' => date(DATE_ATOM),
        'timestamp' => time(),
    ];
    @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES), LOCK_EX);
    @rename($tmp, $heartbeatFile);
};

if ($loopSeconds <= 0) {
    $processed = $handler->tick($force);
    $writeHeartbeat($processed, 'idle');
    echo json_encode([
        'ok' => true,
        'processed' => $processed,
        'peak_memory_bytes' => memory_get_peak_usage(true),
        'time' => date(DATE_ATOM),
    ]) . PHP_EOL;
    exit(0);
}

$shouldStop = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $signalHandler = static function (int $sig) use (&$shouldStop, $logger): void {
        $shouldStop = true;
        $logger->info('cli_worker_signal', ['signal' => $sig]);
    };
    pcntl_signal(SIGTERM, $signalHandler);
    pcntl_signal(SIGINT, $signalHandler);
}

$logger->info('cli_worker_started', ['loop_seconds' => $loopSeconds, 'force' => $force, 'pid' => getmypid()]);
$writeHeartbeat(0, 'started');
while (!$shouldStop) {
    try {
        $processed = $handler->tick($force);
        $writeHeartbeat($processed, 'running');
        if ($processed > 0) {
            echo json_encode(['ok' => true, 'processed' => $processed, 'time' => date(DATE_ATOM)]) . PHP_EOL;
        }
    } catch (Throwable $e) {
        $logger->error('cli_worker_error', ['error' => $e->getMessage()]);
        $writeHeartbeat(0, 'error');
    }
    if (!$shouldStop) {
        sleep($loopSeconds);
    }
}
$writeHeartbeat(0, 'stopped');
$logger->info('cli_worker_stopped', ['pid' => getmypid()]);
