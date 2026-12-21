<?php
declare(strict_types=1);

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/tick?token=' . (getenv('TICK_TOKEN') ?: ($_ENV['TICK_TOKEN'] ?? ''));
$_SERVER['HTTP_X_TICK_TOKEN'] = getenv('TICK_TOKEN') ?: ($_ENV['TICK_TOKEN'] ?? '');

// Run the app bootstrap but invoke handler directly.
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
if (is_file($root . '/.env')) {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}
function env_value(string $key, string $default = ''): string {
    foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)] as $value) {
        if (is_string($value) && $value !== '') return $value;
    }
    return $default;
}
$env = static fn (string $key, string $default = ''): string => env_value($key, $default);
$logger = new App\Support\Logger($root . '/var/logs', $env('ENABLE_LOGS', 'true') !== 'false', (int) $env('LOG_RETENTION_DAYS', '30'));
$store = new App\State\JsonStore($root . '/var/state');
$taxonomy = new App\Catalog\Taxonomy($root . '/config');
$whatsApp = new App\WhatsApp\Client($env('META_PHONE_NUMBER_ID'), $env('META_ACCESS_TOKEN'), $env('META_GRAPH_VERSION', 'v20.0'));
$products = new App\Woo\ProductService($env('WOO_BASE_URL'), $env('WOOREST_KEY'), $env('WOOREST_SECRET'), $env('WOO_WP_USER'), $env('WOOREST_WP_APP_PASSWORD'));
$categories = new App\Woo\CategoryService($env('WOO_BASE_URL'), $env('WOOREST_KEY'), $env('WOOREST_SECRET'), $env('WOO_WP_USER'), $env('WOOREST_WP_APP_PASSWORD'), $taxonomy);
$analyzer = new App\AI\Analyzer($env('AI_PROVIDER') === 'gemini' ? $env('GEMINI_API_KEY') : $env('OPENAI_API_KEY'), $env('AI_PROVIDER') === 'gemini' ? $env('GEMINI_MODEL', 'gemini-2.0-flash') : $env('OPENAI_MODEL', 'gpt-4o-mini'), $env('AI_PROVIDER', 'openai'), $env('GATEWAY_API_URL'), $env('GATEWAY_MODEL'));
$images = new App\Util\ImageProcessor();
$videos = new App\Util\VideoProcessor($env('FFMPEG_PATH', 'ffmpeg'));
$conversation = new App\State\Conversation($store, (int) $env('SESSION_TTL_HOURS', '48'));
$cms = null;
$cmsUrl = $env('CMS_URL');
$cmsToken = $env('CMS_TOKEN');
if ($env('CMS_MODE', 'false') === 'true' && $cmsUrl !== '' && $cmsToken !== '') {
    $cms = new App\Cms\CmsClient($cmsUrl, $cmsToken);
}
$handler = new App\Webhook\Handler(
    $whatsApp, $conversation, $store, $analyzer, $products, $categories, $images, $logger,
    [
        'session_ttl_hours' => (int) $env('SESSION_TTL_HOURS', '48'),
        'auto_analyze' => $env('AUTO_ANALYZE', 'true') === 'true',
        'auto_analyze_delay_seconds' => (int) $env('AUTO_ANALYZE_DELAY_SECONDS', '4'),
        'analysis_confidence_threshold' => (float) $env('ANALYSIS_CONFIDENCE_THRESHOLD', '0.75'),
        'confirmation_keyword' => $env('CONFIRMATION_KEYWORD', 'YES'),
        'allowed_numbers' => array_values(array_filter(array_map('trim', explode(',', $env('ALLOWED_NUMBERS', ''))))),
        'require_start' => $env('REQUIRE_START', 'true') === 'true',
        'business_hours_start' => $env('BUSINESS_HOURS_START', ''),
        'business_hours_end' => $env('BUSINESS_HOURS_END', ''),
        'business_timezone' => $env('BUSINESS_TIMEZONE', 'Asia/Kolkata'),
        'admin_numbers' => array_values(array_filter(array_map('trim', explode(',', $env('ADMIN_NUMBERS', ''))))),
        'picker_base_url' => $env('PICKER_BASE_URL', ''),
        'picker_secret' => $env('PICKER_SECRET', ''),
        'public_base_url' => $env('PUBLIC_BASE_URL', ''),
        'ingestion_enabled' => $env('INGESTION_ENABLED', 'true') === 'true',
        'ingestion_async' => $env('INGESTION_ASYNC', 'false') === 'true',
        'cms_mode' => $env('CMS_MODE', 'false') === 'true',
        'cms_url' => $cmsUrl,
        'cms_token' => $cmsToken,
    ],
    $videos,
    $cms
);
$handler->tick(true);
