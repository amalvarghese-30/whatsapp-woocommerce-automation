<?php

declare(strict_types=1);

use App\AI\Analyzer;
use App\Cms\CmsClient;
use App\Catalog\Taxonomy;
use App\Lang\Messages;
use App\State\Conversation;
use App\State\JsonStore;
use App\Support\Logger;
use App\Util\ImageProcessor;
use App\Util\VideoProcessor;
use App\Webhook\Handler;
use App\Webhook\PickerLink;
use App\Webhook\PickerPage;
use App\Webhook\Signature;
use App\Webhook\TickAuth;
use App\WhatsApp\Client;
use App\Woo\CategoryService;
use App\Woo\ProductService;
use Dotenv\Dotenv;
use Slim\Factory\AppFactory;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);

if (is_file($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

/**
 * Read a config value from the environment.
 *
 * Dotenv loads `.env` into $_ENV/$_SERVER as well as the process environment,
 * and a variable declared empty there (`KEY=`) lands as an empty string that
 * shadows a real value exported by the shell or the host. So every source is
 * checked and the first non-empty one wins; only then does the default apply.
 */
function env_value(string $key, string $default = ''): string
{
    foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)] as $value) {
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    return $default;
}

$env = static fn (string $key, string $default = ''): string => env_value($key, $default);

// Secrets must never reach the logs.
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

$logger = new Logger($root . '/var/logs', $env('ENABLE_LOGS', 'true') !== 'false', (int) $env('LOG_RETENTION_DAYS', '30'));
$logger->info('boot', ['php' => PHP_VERSION]);

$verifyToken = $env('META_VERIFY_TOKEN');
$appSecret = $env('META_APP_SECRET');
$tickToken = $env('TICK_TOKEN');

$app = AppFactory::create();

// Support serving from a subdirectory (no URL rewriting required): detect the
// base path from SCRIPT_NAME so both /subdir/webhook and /subdir/index.php/webhook work.
$basePath = app_base_path();
if ($basePath !== '') {
    $app->setBasePath($basePath);
}

$app->addBodyParsingMiddleware();

$errorMiddleware = $app->addErrorMiddleware(true, true, false);
$errorMiddleware->getDefaultErrorHandler()->forceContentType('application/json');

$app->add(function ($request, $handler) use ($logger) {
    try {
        $response = $handler->handle($request);
    } catch (\Throwable $e) {
        $logger->error('route_error', ['path' => $request->getUri()->getPath(), 'error' => $e->getMessage()]);
        throw $e;
    }

    return $response;
});

$app->get('/webhook', function ($request, $response) use ($verifyToken) {
    $query = $request->getQueryParams();
    $mode = (string) ($query['hub_mode'] ?? '');
    $token = (string) ($query['hub_verify_token'] ?? '');
    $challenge = (string) ($query['hub_challenge'] ?? '');

    if ($mode === 'subscribe' && $token !== '' && hash_equals($verifyToken, $token)) {
        $response->getBody()->write($challenge);

        return $response->withStatus(200);
    }

    if ($mode === '') {
        $response->getBody()->write('Webhook endpoint is live. Waiting for Meta verification...');

        return $response->withStatus(200);
    }

    $response->getBody()->write(json_encode(['error' => 'verification failed']));

    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
});

$app->get('/', function ($request, $response) {
    $base = 'https://' . ($request->getUri()->getHost() ?? '') . $request->getUri()->getBasePath();
    $response->getBody()->write(
        'WhatsApp → WooCommerce Product Bot is running.<br>'
        . 'Webhook: <a href="' . $base . '/webhook">' . $base . '/webhook</a>'
    );

    return $response;
});

$app->post('/webhook', function ($request, $response) use ($appSecret, $logger) {
    $body = $request->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    $raw = (string) $body;

    $signature = $request->getHeaderLine('X-Hub-Signature-256');
    if (!Signature::verify($raw, $signature, $appSecret)) {
        $logger->warn('signature_invalid', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '-']);
        $response->getBody()->write(json_encode(['error' => 'invalid signature']));

        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }

    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        $payload = (array) $request->getParsedBody();
    }

    $statuses = $payload['entry'][0]['changes'][0]['value']['statuses'] ?? [];
    $logger->info('webhook_received', [
        'messages' => count($payload['entry'][0]['changes'][0]['value']['messages'] ?? []),
        'statuses' => count($statuses),
    ]);
    foreach ((array) $statuses as $st) {
        if (!is_array($st)) {
            continue;
        }
        $err = $st['errors'][0] ?? null;
        $ctx = ['status' => (string) ($st['status'] ?? 'unknown')];
        if (is_array($err)) {
            $ctx['error_code'] = (string) ($err['code'] ?? '');
            $ctx['error_title'] = (string) ($err['title'] ?? '');
        }
        $logger->log(is_array($err) ? 'error' : 'info', 'wa_delivery_status', $ctx);
    }

    $handler = services()->handler();

    // Acknowledge fast: persist the webhook payload durably first.
    $handler->enqueueWebhook($payload);

    // True async mode: when INGESTION_ASYNC=true, return 200 immediately and
    // let the independent CLI worker (bin/tick.php) or cron POST /tick drain jobs.
    if (env_value('INGESTION_ASYNC', 'false') === 'true') {
        $response->getBody()->write('{"ok":true,"queued":true}');

        return $response->withStatus(200)->withHeader('Content-Type', 'application/json');
    }

    if (function_exists('fastcgi_finish_request')) {
        http_response_code(200);
        header('Content-Type: application/json');
        echo '{"ok":true}';
        flush();
        fastcgi_finish_request();
        try { $handler->tick(false); } catch (\Throwable $e) { $logger->error('post_ack_tick_failed', ['error' => $e->getMessage()]); }
        exit;
    }

    // Non-fastcgi (tests/dev): process synchronously via cron-style tick.
    try { $handler->tick(false); } catch (\Throwable $e) { $logger->error('sync_tick_failed', ['error' => $e->getMessage()]); }

    return $response->withStatus(200);
});

$app->get('/health', function ($request, $response) use ($env) {
    $video = new VideoProcessor($env('FFMPEG_PATH', 'ffmpeg'));
    $response->getBody()->write(json_encode([
        'status' => 'ok',
        'time' => date(DATE_ATOM),
        'video' => $video->diagnostics(),
    ]));

    return $response->withHeader('Content-Type', 'application/json');
});

/**
 * Cron/tick worker: analyses conversations whose quiet period elapsed.
 * Requires TICK_TOKEN (header X-Tick-Token or ?token=). Disabled when unset.
 * Optional ?force=1 analyses every collecting conversation with photos.
 */
$app->post('/tick', function ($request, $response) use ($tickToken) {
    $provided = $request->getHeaderLine('X-Tick-Token');
    if ($provided === '') {
        $provided = (string) ($request->getQueryParams()['token'] ?? '');
    }

    if (!TickAuth::authorize($provided, $tickToken)) {
        $response->getBody()->write(json_encode(['error' => 'unauthorized']));

        return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
    }

    $force = (string) ($request->getQueryParams()['force'] ?? '') === '1';
    $processed = services()->handler()->tick($force);
    $response->getBody()->write(json_encode(['processed' => $processed, 'time' => date(DATE_ATOM)]));

    return $response->withHeader('Content-Type', 'application/json');
});

function services(): object
{
    static $services = null;

    if ($services === null) {
        $root = dirname(__DIR__);

        $env = static fn (string $key, string $default = ''): string => env_value($key, $default);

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

        $pickerBase = $env('APP_URL');
        if ($pickerBase === '') {
            $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
                || (($_SERVER['SERVER_PORT'] ?? '') === '443');
            $pickerBase = $host === '' ? '' : ($https ? 'https://' : 'http://') . $host . app_base_path();
        }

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
                'picker_url' => $pickerBase,
                'picker_secret' => $env('PICKER_SECRET', $env('META_APP_SECRET')),
                'picker_ttl' => max(5, (int) $env('PICKER_TTL_MINUTES', '60')) * 60,
                'category_roots' => array_values(array_filter(array_map('trim', explode(',', $env('CATEGORY_ROOTS', 'Bags,Electronics,Men,Women,Designer'))))),
                'category_quick' => array_values(array_filter(array_map('trim', explode(',', $env('CATEGORY_QUICK', "Men's Shoes,Crocs,Flip - Flop,Mens Watches,Mens Sunglasses,Men's Frames,Pens,Ladies Watches,Ladies Sunglasses,Women's Frames,Designer Watch,Dress,Hand Bag"))))),
                'video_mode' => (static function (string $value): string {
                    $value = strtolower(trim($value));
                    if (in_array($value, ['false', 'none', '0', 'off'], true)) {
                        return 'none';
                    }
                    if (in_array($value, ['description', 'desc', 'inline'], true)) {
                        return 'description';
                    }
                    return 'gallery';
                })($env('VIDEO_EMBED', 'gallery')),
                'media_dir' => $root . '/var/media',
                'cms_mode' => $env('CMS_MODE', 'false') === 'true',
                'ingestion_enabled' => $env('INGESTION_ENABLED', 'true') === 'true',
                'ingestion_async' => $env('INGESTION_ASYNC', 'false') === 'true',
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

        $services = new class ($handler, $categoryService, $store, $logger) {
            public function __construct(
                private Handler $h,
                private CategoryService $categories,
                private JsonStore $store,
                private Logger $logger
            ) {
            }

            public function handler(): Handler
            {
                return $this->h;
            }

            public function conversation(): Conversation
            {
                return new Conversation($this->store, 86400);
            }

            public function taxonomy(): ?Taxonomy
            {
                try {
                    return $this->categories->taxonomy();
                } catch (\Throwable $e) {
                    $this->logger->warn('category_fetch_failed', ['error' => $e->getMessage()]);

                    return null;
                }
            }

            public function logger(): Logger
            {
                return $this->logger;
            }

            public function pickerSecret(): string
            {
                // An empty PICKER_SECRET must fall through to the app secret.
                return env_value('PICKER_SECRET', env_value('META_APP_SECRET'));
            }
        };
    }

    return $services;
}

/**
 * Base path this app is served from ('' when at the domain root). Works without
 * URL rewriting, so /subdir/webhook and /subdir/index.php/webhook both route.
 */
function app_base_path(): string
{
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $uriPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
    if ($script === '' || $uriPath === '') {
        return '';
    }

    $basePath = str_starts_with($uriPath, $script) ? $script : dirname($script);
    if ($basePath === '/' || $basePath === '\\' || $basePath === '.') {
        return '';
    }

    return rtrim($basePath, '/');
}

/** HTML response with the headers a public, token-addressed page needs. */
function htmlPage($response, int $code, string $html)
{
    $response->getBody()->write($html);

    return $response
        ->withStatus($code)
        ->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->withHeader('Cache-Control', 'no-store, max-age=0')
        ->withHeader('X-Frame-Options', 'DENY')
        ->withHeader('Referrer-Policy', 'no-referrer')
        ->withHeader(
            'Content-Security-Policy',
            "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; base-uri 'none'"
        );
}

/**
 * Hosted category picker. Opened from the WhatsApp button: a searchable list of
 * every category in the store. The signed token ties the page to one
 * conversation, so a stray or stale URL cannot attach anything.
 */
$app->get('/pick/{token}', function ($request, $response, array $args) {
    $services = services();
    $link = PickerLink::inspect((string) ($args['token'] ?? ''), $services->pickerSecret());

    if (!$link['ok']) {
        $key = $link['reason'] === 'expired' ? 'expired' : 'invalid';

        return htmlPage($response, 410, PickerPage::notice(
            PickerPage::text($key),
            PickerPage::text($key . '_body')
        ));
    }

    $taxonomy = $services->taxonomy();
    if ($taxonomy === null) {
        return htmlPage($response, 503, PickerPage::notice(
            'Categories are unavailable',
            'The store did not answer just now. Go back to WhatsApp and reply PICK in a moment.'
        ));
    }

    $data = $services->conversation()->get($link['from']);

    $options = [];
    foreach ($taxonomy->all() as $node) {
        $path = (array) ($node['path'] ?? []);
        $options[] = [
            'id' => (int) $node['id'],
            'name' => (string) $node['name'],
            'label' => (string) $node['label'],
            'parent_label' => implode(' › ', array_slice($path, 0, -1)),
            'depth' => (int) ($node['depth'] ?? 0),
            'root' => (string) ($path[0] ?? $node['name']),
            'children' => count($taxonomy->children((int) $node['id'])),
        ];
    }
    usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

    $suggested = isset($data['category_suggestion']['id']) ? (int) $data['category_suggestion']['id'] : null;

    return htmlPage($response, 200, PickerPage::render(
        $options,
        $request->getUri()->getPath(),
        $suggested
    ));
});

$app->post('/pick/{token}', function ($request, $response, array $args) {
    $services = services();
    $link = PickerLink::inspect((string) ($args['token'] ?? ''), $services->pickerSecret());

    if (!$link['ok']) {
        $key = $link['reason'] === 'expired' ? 'expired' : 'invalid';

        return htmlPage($response, 410, PickerPage::notice(
            PickerPage::text($key),
            PickerPage::text($key . '_body')
        ));
    }

    $data = $services->conversation()->get($link['from']);

    $body = (array) $request->getParsedBody();
    $raw = trim((string) ($body['category_id'] ?? ''));
    if ($raw === '') {
        return htmlPage($response, 400, PickerPage::notice(
            PickerPage::text('invalid'),
            PickerPage::text('invalid_body')
        ));
    }

    $id = $raw === 'none' ? null : (int) $raw;

    // Resolve the label up front: the pick is saved before the preview is sent,
    // so a WhatsApp delivery failure must not turn a real pick into "skipped".
    $label = '';
    if ($id !== null && $id > 0) {
        $node = $services->taxonomy()?->find($id);
        if ($node !== null) {
            $label = (string) $node['label'];
        }
    }

    try {
        $result = $services->handler()->applyCategoryPick($link['from'], $id);
    } catch (\Throwable $e) {
        // The pick is saved before the WhatsApp preview is sent, so a delivery
        // failure must not look like a failed selection to the operator.
        $services->logger()->warn('picker_apply_failed', [
            'corr' => Logger::correlationId($link['from']),
            'error' => $e->getMessage(),
        ]);
        $result = ['ok' => true, 'reason' => 'applied', 'label' => $label];
    }

    if (($result['ok'] ?? false) !== true) {
        $reason = (string) ($result['reason'] ?? 'invalid');
        $key = match ($reason) {
            'unknown_category' => 'unknown_category',
            'stale' => 'stale',
            default => 'expired',
        };

        return htmlPage($response, 409, PickerPage::notice(
            PickerPage::text($key),
            PickerPage::text($key . '_body')
        ));
    }

    if ($id === null || $id <= 0) {
        return htmlPage($response, 200, PickerPage::notice(
            PickerPage::text('skipped'),
            PickerPage::text('skipped_body')
        ));
    }

    $label = (string) ($result['label'] ?? '') !== '' ? (string) $result['label'] : $label;
    if ($label === '') {
        $label = '#' . $id;
    }

    return htmlPage($response, 200, PickerPage::notice(
        PickerPage::text('applied'),
        PickerPage::text('applied_body', ['label' => $label])
    ));
});

$app->run();
