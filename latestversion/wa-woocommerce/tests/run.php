<?php

declare(strict_types=1);

/**
 * Automated test suite for the WhatsApp -> WooCommerce product automation system (v13).
 *
 * Plain PHP (no PHPUnit) per this repo's existing convention. Every behavioural
 * test drives the REAL Handler state machine with fakes only at the network
 * boundaries (WhatsApp Cloud API, WooCommerce/WordPress, the AI provider).
 * Catalog tests exercise the real taxonomy/pricing/copy classes directly; the
 * WooCommerce payload mapping is tested through the real ProductService with
 * reflection (no network).
 *
 * Run:  php tests/run.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\AI\Analyzer;
use App\Cms\CmsClient;
use App\Catalog\Audience;
use App\Catalog\DescriptionSanitizer;
use App\Catalog\PriceNormalizer;
use App\Catalog\Taxonomy;
use App\Lang\Messages;
use App\Pricing\MarginCalculator;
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
use App\Woo\WooRequestException;

// --------------------------------------------------------------------- fakes

final class FakeWhatsApp extends Client
{
    /** @var array<int, array<string, mixed>> */
    public static array $sent = [];
    /** @var array<int, string> */
    public static array $downloads = [];
    public static ?string $failBodyContains = null;
    public static bool $failList = false;
    public static bool $failButtons = false;
    public static bool $failCta = false;
    /** @var array<int, string> */
    public static array $failDownloadIds = [];
    public static ?string $forceBytes = null;
    /** @var array<string, string> media id => raw bytes override */
    public static array $byteOverrides = [];
    /** @var array<string, string> */
    private static array $jpegCache = [];

    public function __construct()
    {
    }

    public function sendText(string $to, string $text): array
    {
        if (self::$failBodyContains !== null && $text !== '' && str_contains($text, self::$failBodyContains)) {
            throw new \RuntimeException('simulated WhatsApp outage');
        }
        self::$sent[] = ['to' => $to, 'type' => 'text', 'body' => $text];

        return [];
    }

    public function sendButtons(string $to, string $body, array $buttons, ?string $header = null): array
    {
        if (self::$failButtons) {
            throw new \RuntimeException('simulated buttons outage');
        }
        self::$sent[] = ['to' => $to, 'type' => 'buttons', 'body' => $body, 'ids' => array_column($buttons, 'id')];

        return [];
    }

    public function sendList(string $to, string $body, string $buttonText, array $rows, string $sectionTitle = 'Actions'): array
    {
        if (self::$failList) {
            throw new \RuntimeException('simulated list outage');
        }
        self::$sent[] = ['to' => $to, 'type' => 'list', 'body' => $body, 'ids' => array_column($rows, 'id'), 'titles' => array_column($rows, 'title')];

        return [];
    }

    public function sendCtaUrl(string $to, string $body, string $buttonText, string $url): array
    {
        if (self::$failCta) {
            throw new \RuntimeException('simulated cta outage');
        }
        self::$sent[] = ['to' => $to, 'type' => 'cta', 'body' => $body, 'button' => $buttonText, 'url' => $url];

        return [];
    }

    public function getMediaUrl(string $mediaId): ?string
    {
        return 'https://example.invalid/' . $mediaId;
    }

    public function downloadMedia(string $mediaId): string
    {
        if (in_array($mediaId, self::$failDownloadIds, true)) {
            throw new \RuntimeException('simulated media outage');
        }
        self::$downloads[] = $mediaId;

        if (self::$forceBytes !== null) {
            return self::$forceBytes;
        }
        if (isset(self::$byteOverrides[$mediaId])) {
            return self::$byteOverrides[$mediaId];
        }

        return self::jpegFor($mediaId);
    }

    /** Deterministic, distinct valid JPEG bytes per media id. */
    public static function jpegFor(string $seed): string
    {
        if (isset(self::$jpegCache[$seed])) {
            return self::$jpegCache[$seed];
        }

        $hash = md5($seed);
        $image = imagecreatetruecolor(8, 8);
        $colour = imagecolorallocate(
            $image,
            hexdec(substr($hash, 0, 2)),
            hexdec(substr($hash, 2, 2)),
            hexdec(substr($hash, 4, 2))
        );
        imagefill($image, 0, 0, $colour);
        ob_start();
        imagejpeg($image, null, 80);
        $bytes = (string) ob_get_clean();

        return self::$jpegCache[$seed] = $bytes;
    }

    /** @return array<int, string> */
    public static function bodies(): array
    {
        return array_map(static fn (array $s): string => (string) ($s['body'] ?? ''), self::$sent);
    }

    public static function lastBody(): string
    {
        $bodies = self::bodies();

        return (string) end($bodies);
    }

    public static function reset(): void
    {
        self::$sent = [];
        self::$downloads = [];
        self::$failBodyContains = null;
        self::$failList = false;
        self::$failButtons = false;
        self::$failCta = false;
        self::$failDownloadIds = [];
        self::$forceBytes = null;
        self::$byteOverrides = [];
    }
}

final class FakeCms extends CmsClient
{
    /** @var array<int, array<string, mixed>> */
    public static array $intakes = [];
    /** @var array<int, array<string, mixed>> */
    public static array $media = [];
    public static bool $failIntake = false;
    public static bool $failMedia = false;

    public function __construct()
    {
        parent::__construct('https://cms.invalid', 'test-token');
    }

    public function intake(array $payload): array
    {
        if (self::$failIntake) {
            return ['ok' => false, 'error' => 'simulated CMS outage'];
        }
        self::$intakes[] = $payload;

        return ['ok' => true, 'ref' => (string) ($payload['ref'] ?? 'AAAAAAAA')];
    }

    public function media(string $ref, array $payload): array
    {
        if (self::$failMedia) {
            return ['ok' => false, 'error' => 'simulated media outage'];
        }
        self::$media[] = ['ref' => $ref] + $payload;

        return ['ok' => true];
    }

    public static function reset(): void
    {
        self::$intakes = [];
        self::$media = [];
        self::$failIntake = false;
        self::$failMedia = false;
    }
}

final class FakeAnalyzer extends Analyzer
{
    public array $payload;
    public ?string $throwMessage = null;
    public int $calls = 0;
    /** @var array<int, array<string, mixed>> */
    public array $lastHints = [];
    /** @var array<string, mixed> */
    public array $lastFields = [];
    public int $lastImageCount = 0;

    public function __construct(array $payload)
    {
        parent::__construct('test-key', 'test-model', 'openai');
        $this->payload = $payload;
    }

    public function analyze(array $images, array $fields, array $taxonomyHints = []): array
    {
        $this->calls++;
        $this->lastHints = $taxonomyHints;
        $this->lastFields = $fields;
        $this->lastImageCount = count($images);
        if ($this->throwMessage !== null) {
            throw new \RuntimeException($this->throwMessage);
        }

        return $this->payload;
    }
}

/** Drives the REAL Analyzer::analyze() with scripted model completions. */
final class ScriptedAnalyzer extends Analyzer
{
    /** @var array<int, string|\Throwable> */
    private array $queue;
    /** @var array<int, int> */
    public array $calls = [];

    /** @param array<int, string|\Throwable> $responses */
    public function __construct(array $responses)
    {
        parent::__construct('test-key', 'test-model', 'openai');
        $this->queue = $responses;
    }

    protected function complete(string $system, string $user, array $images): string
    {
        $this->calls[] = count($this->calls);
        if ($this->queue === []) {
            throw new \RuntimeException('script exhausted');
        }
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return (string) $next;
    }
}

/**
 * Real Analyzer wired to a stubbed Guzzle transport, so the model-fallback
 * logic in complete() is exercised against real HTTP-status handling.
 */
final class HttpStubAnalyzer extends Analyzer
{
    public function __construct(string $model, array $fallbacks, \GuzzleHttp\Client $client)
    {
        parent::__construct('test-key', $model, 'gemini', $fallbacks);
        $this->http = $client;
    }
}

/** Replaces ffmpeg in tests: returns deterministic small JPEG frames. */
class FakeVideoProcessor extends VideoProcessor
{
    public bool $available = true;
    public ?string $throwMessage = null;
    public int $calls = 0;
    public int $frames = 2;

    public function __construct()
    {
        parent::__construct('ffmpeg', 3, 1024);
    }

    public function available(): bool
    {
        return $this->available;
    }

    /** @return array<int, array{name: string, mime: string, base64: string}> */
    public function extract(string $bytes, string $mime, string $name): array
    {
        $this->calls++;
        if ($this->throwMessage !== null) {
            throw new \RuntimeException($this->throwMessage);
        }

        $out = [];
        for ($i = 1; $i <= $this->frames; $i++) {
            $out[] = [
                'name' => $name . '-frame-' . $i . '.jpg',
                'mime' => 'image/jpeg',
                'base64' => base64_encode(FakeWhatsApp::jpegFor($name . ':' . $i)),
            ];
        }

        return $out;
    }
}

final class FakeProducts extends ProductService
{
    /** @var array<int, array<string, mixed>> */
    public static array $attempts = [];
    /** @var array<string, array<string, mixed>> */
    public static array $store = [];
    public static ?string $failMode = null;
    /** @var array<int, array{id: int, name: string, parent: int}> */
    public static array $categories = [];
    public static bool $categoriesThrow = false;
    public static int $nextId = 501;
    public static string $currency = 'INR';

    public function __construct()
    {
        parent::__construct('https://store.test', 'ck_test_fake_consumer_key', 'cs_test_fake_secret_key', 'admin', 'app-pass-test-fake');
    }

    public function fetchCategories(): array
    {
        if (self::$categoriesThrow) {
            throw new \RuntimeException('WooCommerce GET products/categories failed (503)');
        }

        return self::$categories;
    }

    public function storeCurrency(): ?string
    {
        return self::$currency;
    }

    public function createCategory(string $name, int $parentId = 0): array
    {
        self::$attempts[] = ['kind' => 'category', 'name' => $name, 'parent' => $parentId];
        $id = self::$nextId++;

        return ['id' => $id, 'name' => $name, 'parent' => $parentId];
    }

    public function findBySubmissionId(string $submissionId, string $title = ''): ?array
    {
        return self::$store[$submissionId] ?? null;
    }

    public function createProduct(array $data, array $images, string $status = 'draft', string $submissionId = ''): array
    {
        if ($submissionId !== '' && isset(self::$store[$submissionId])) {
            self::$attempts[] = ['kind' => 'reconcile', 'status' => $status];

            return self::$store[$submissionId] + ['reconciled' => true];
        }

        $mode = self::$failMode;
        $firstImage = $images[0]['name'] ?? '';

        if ($mode === 'all_upload') {
            self::$attempts[] = ['kind' => 'product', 'status' => $status, 'fail' => 'all_upload'];
            throw new \RuntimeException('all image uploads failed: media upload failed: 401 unauthorized');
        }
        if ($mode === 'certain') {
            self::$attempts[] = ['kind' => 'product', 'status' => $status, 'fail' => 'certain'];
            throw new \RuntimeException('WooCommerce POST products failed (500): internal server error');
        }
        if ($mode === 'uncertain') {
            self::$attempts[] = ['kind' => 'product', 'status' => $status, 'fail' => 'uncertain'];
            // The store actually processed it even though the response never arrived.
            $result = self::makeResult(self::$nextId++, $status, $data, count($images), $firstImage);
            if ($submissionId !== '') {
                self::$store[$submissionId] = $result;
            }
            throw new \RuntimeException('uncertain: operation timed out');
        }

        $result = self::makeResult(self::$nextId++, $status, $data, count($images), $firstImage);
        if ($mode === 'partial') {
            $result['upload_failures'] = 1;
        }
        self::$attempts[] = [
            'kind' => 'product',
            'status' => $status,
            'data' => $data,
            'images' => count($images),
            'first_image' => $firstImage,
            'submission_id' => $submissionId,
        ];
        if ($submissionId !== '') {
            self::$store[$submissionId] = $result;
        }

        return $result;
    }

    public function updateProduct(int $id, array $data, string $status = 'publish'): array
    {
        self::$attempts[] = ['kind' => 'update', 'id' => $id, 'status' => $status, 'data' => $data];

        return self::makeResult($id, $status, $data, 0, '');
    }

    /** @return array<string, mixed> */
    private static function makeResult(int $id, string $status, array $data, int $imageCount, string $firstImage): array
    {
        // Mirrors the real ProductService: clips handed over in $data become
        // uploaded media entries the handler can reuse on draft -> publish.
        $videoMedia = [];
        foreach ((array) ($data['videos'] ?? []) as $i => $video) {
            $videoMedia[] = ['id' => 9100 + (int) $i, 'url' => 'https://store.test/wp-content/uploads/wa-video-' . ((int) $i + 1) . '.mp4'];
        }
        $existing = [];
        foreach ((array) ($data['video_media'] ?? []) as $entry) {
            if (is_array($entry) && (int) ($entry['id'] ?? 0) > 0) {
                $existing[] = $entry;
            }
        }

        return [
            'id' => $id,
            'status' => $status,
            'permalink' => $status === 'publish' ? 'https://store.test/?p=' . $id : null,
            'edit_link' => 'https://store.test/wp-admin/post.php?post=' . $id . '&action=edit',
            'media_ids' => array_slice([9001, 9002, 9003, 9004, 9005, 9006, 9007, 9008], 0, max(1, $imageCount)),
            'upload_failures' => 0,
            'reconciled' => false,
            'video_media' => $existing !== [] ? $existing : $videoMedia,
            'video_failures' => 0,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public static function productAttempts(): array
    {
        return array_values(array_filter(self::$attempts, static fn (array $a): bool => $a['kind'] === 'product'));
    }

    /** @return array<int, array<string, mixed>> */
    public static function updateAttempts(): array
    {
        return array_values(array_filter(self::$attempts, static fn (array $a): bool => $a['kind'] === 'update'));
    }

    /** @return array<int, array<string, mixed>> */
    public static function categoryAttempts(): array
    {
        return array_values(array_filter(self::$attempts, static fn (array $a): bool => $a['kind'] === 'category'));
    }

    public static function reset(): void
    {
        self::$attempts = [];
        self::$store = [];
        self::$failMode = null;
        self::$categoriesThrow = false;
        self::$nextId = 501;
        self::$currency = 'INR';
        self::$categories = [
            ['id' => 5, 'name' => 'Watches', 'parent' => 0],
            ['id' => 9, 'name' => 'Bags', 'parent' => 0],
        ];
    }
}

/**
 * Real ProductService logic with a scripted REST transport, so the
 * idempotency/reconciliation paths can be tested without a network.
 */
final class ScriptedProducts extends ProductService
{
    /** @var array<int, array{method: string, path: string, options: array<string, mixed>}> */
    public static array $requests = [];
    /** @var callable|null */
    public static $handler = null;

    public function __construct()
    {
        parent::__construct('https://store.test', 'ck_test_fake_consumer_key', 'cs_test_fake_secret_key', 'admin', 'app-pass-test-fake');
    }

    protected function wcRequest(string $method, string $path, array $options = []): array
    {
        self::$requests[] = ['method' => $method, 'path' => $path, 'options' => $options];
        if (self::$handler === null) {
            throw new \RuntimeException('no scripted response for ' . $method . ' ' . $path);
        }

        $handler = self::$handler;

        return $handler($method, $path, $options);
    }

    /** @return array<int, array{method: string, path: string, options: array<string, mixed>}> */
    public static function requestsFor(string $method, string $path): array
    {
        return array_values(array_filter(
            self::$requests,
            static fn (array $r): bool => $r['method'] === $method && $r['path'] === $path
        ));
    }

    public static function reset(): void
    {
        self::$requests = [];
        self::$handler = null;
    }
}

// ------------------------------------------------------------------ harness

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;
$GLOBALS['failures'] = [];
$GLOBALS['mid'] = 0;

function nextId(): string
{
    return 'w' . (++$GLOBALS['mid']);
}

function t(string $name, callable $fn): void
{
    try {
        $fn();
        echo "  ok    {$name}\n";
        $GLOBALS['pass']++;
    } catch (\Throwable $e) {
        echo "  FAIL  {$name}: {$e->getMessage()}\n";
        $GLOBALS['fail']++;
        $GLOBALS['failures'][] = $name;
    }
}

function ok(bool $cond, string $msg = 'assertion failed'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function contains(array $haystack, string $needle, string $msg = ''): void
{
    foreach ($haystack as $item) {
        if (is_string($item) && str_contains($item, $needle)) {
            return;
        }
    }
    throw new \RuntimeException($msg !== '' ? $msg : 'none of ' . count($haystack) . ' messages contained "' . $needle . '"');
}

function notContains(array $haystack, string $needle, string $msg = ''): void
{
    foreach ($haystack as $item) {
        if (is_string($item) && str_contains($item, $needle)) {
            throw new \RuntimeException($msg !== '' ? $msg : 'a message contained "' . $needle . '"');
        }
    }
}

function payload(array $msg): array
{
    return ['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [$msg]]]]]]];
}

/** Combine several single-message payloads into one webhook delivery. */
function batchPayload(array ...$payloads): array
{
    $messages = [];
    foreach ($payloads as $single) {
        foreach ($single['entry'][0]['changes'][0]['value']['messages'] as $message) {
            $messages[] = $message;
        }
    }

    return ['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => $messages]]]]]];
}

function mkText(string $from, string $body): array
{
    return payload(['from' => $from, 'id' => nextId(), 'type' => 'text', 'text' => ['body' => $body]]);
}

function mkImage(string $from, string $mediaId, string $mime = 'image/jpeg'): array
{
    return payload(['from' => $from, 'id' => nextId(), 'type' => 'image', 'image' => ['id' => $mediaId, 'mime_type' => $mime]]);
}

function mkVideo(string $from, string $mediaId, string $mime = 'video/mp4'): array
{
    return payload(['from' => $from, 'id' => nextId(), 'type' => 'video', 'video' => ['id' => $mediaId, 'mime_type' => $mime]]);
}

function mkInteractive(string $from, string $id): array
{
    return payload([
        'from' => $from,
        'id' => nextId(),
        'type' => 'interactive',
        'interactive' => ['button_reply' => ['id' => $id]],
    ]);
}

function mkType(string $from, string $type): array
{
    return payload(['from' => $from, 'id' => nextId(), 'type' => $type, $type => ['id' => 'x', 'mime_type' => 'application/pdf']]);
}

/** @var array{handler: Handler, store: JsonStore, conv: Conversation, analyzer: FakeAnalyzer, products: FakeProducts, cats: CategoryService, dir: string} */
function env(array $config = []): object
{
    FakeWhatsApp::reset();
    FakeProducts::reset();
    FakeCms::reset();

    $dir = sys_get_temp_dir() . '/wa-run-' . bin2hex(random_bytes(5));
    $store = new JsonStore($dir);
    $conv = new Conversation($store, 86400);
    $analyzer = new FakeAnalyzer(defaultPayload());
    $products = new FakeProducts();
    $cats = new CategoryService($products, $dir . '/cat-cache.json', 900, false);
    $logger = new Logger($dir . '/logs', true);
    $video = new FakeVideoProcessor();

    // Offline tests must never sleep in the post-response drain.
    $config += [
        'auto_analyze_inline' => false,
        'auto_analyze_seconds' => 0,
        // Keep the suite fast; production debounces the photo count by 2s.
        'ack_debounce_seconds' => 0,
        'media_dir' => $dir . '/media',
        'cms' => null,
    ];

    $handler = new Handler(
        new FakeWhatsApp(),
        $conv,
        $store,
        $analyzer,
        $products,
        $cats,
        new ImageProcessor(),
        $logger,
        $config,
        $video,
        $config['cms']
    );

    return (object) [
        'handler' => $handler,
        'store' => $store,
        'conv' => $conv,
        'analyzer' => $analyzer,
        'products' => $products,
        'cats' => $cats,
        'video' => $video,
        'dir' => $dir,
    ];
}

function send(object $env, array $payload): void
{
    $env->handler->handle($payload);
}

function defaultPayload(): array
{
    return [
        'title' => 'Silver Chronograph Watch',
        'short_description' => 'A silver chronograph watch with a black dial.',
        'description' => 'A silver stainless steel chronograph watch with a black dial and a brown leather strap.',
        'category' => 'Watches',
        'category_path' => '',
        'audience' => 'unknown',
        'audience_confidence' => 0.0,
        // Prices are never invented by the AI; the user supplies them.
        'mrp' => '',
        'price' => '',
        'sale_price' => '',
        'currency' => 'INR',
        'tags' => ['watch', 'chronograph', 'silver'],
        'keywords' => ['silver case', 'black dial', 'brown leather strap'],
        'attributes' => [['name' => 'Color', 'value' => 'Silver']],
        'seo_title' => 'Silver Chronograph Watch',
        'seo_description' => 'Shop silver chronograph watch.',
        'missing_info' => [],
        'inconsistencies' => [],
        'warnings' => [],
        'generated_fields' => ['title', 'description'],
    ];
}

function startEn(object $env, string $from): void
{
    send($env, mkText($from, 'START'));
}

/** Send the normal collection batch (without analysing). */
function collect(object $env, string $from, string $prefix = 'IMG', int $images = 1, ?string $price = 'MRP 1499', ?string $sale = null): void
{
    startEn($env, $from);
    for ($i = 1; $i <= $images; $i++) {
        send($env, mkImage($from, $prefix . $i));
    }
    if ($price !== null) {
        send($env, mkText($from, $price));
    }
    if ($sale !== null) {
        send($env, mkText($from, $sale));
    }
}

/** @return array<string, mixed> conversation state after reaching PREVIEW_READY */
function reachPreview(object $env, string $from, string $prefix = 'IMG', int $images = 1, ?string $price = 'MRP 1499', ?string $sale = null): array
{
    collect($env, $from, $prefix, $images, $price, $sale);
    finishAnalysis($env, $from);

    return $env->store->get($from);
}

/**
 * Analyse and then do what an operator does next: pick a category. The bot
 * never attaches one on its own, so every path to the preview goes through
 * this selection.
 */
function finishAnalysis(object $env, string $from): void
{
    send($env, mkText($from, 'ANALYZE'));
    pickCategory($env, $from);
    answerTag($env, $from);
}

/**
 * Simulate the operator tapping a category in the picker. No-op unless the
 * conversation is actually waiting for that pick.
 */
function pickCategory(object $env, string $from, ?int $id = null, bool $answerTag = true): void
{
    $data = $env->store->get($from);
    $q = $data['pending_questions'][0] ?? [];
    if (($data['state'] ?? '') !== Conversation::STATE_CLARIFYING || ($q['kind'] ?? '') !== 'picker') {
        return;
    }

    if ($id === null) {
        $id = (int) ($data['category_suggestion']['id'] ?? 0);
    }
    if ($id <= 0) {
        $id = (int) (FakeProducts::$categories[0]['id'] ?? 0);
    }

    $env->handler->applyCategoryPick($from, $id > 0 ? $id : null);
    if ($answerTag) {
        answerTag($env, $from);
    }
}

/** Answer the retailer-tag question if it is the current one. */
function answerTag(object $env, string $from, ?string $value = null): void
{
    $data = $env->store->get($from);
    $q = $data['pending_questions'][0] ?? [];
    if (($data['state'] ?? '') === Conversation::STATE_CLARIFYING && ($q['field'] ?? '') === 'retailer_tag') {
        send($env, mkText($from, $value ?? 'SKIP'));
    }
}

function act(string $action, array $data): string
{
    return 'ACT:' . $action . ':' . $data['epoch'] . ':' . (int) $data['version'];
}

function pubConfirm(array $data): string
{
    return 'PUB_CONFIRM:' . $data['epoch'] . ':' . (int) $data['version'];
}

// ================================================================ TESTS

echo "— English-only start\n";

t('START goes straight to collecting with English instructions', function () {
    $env = env();
    $from = '15550000101';
    send($env, mkText($from, 'START'));

    $last = end(FakeWhatsApp::$sent);
    ok($last['type'] === 'buttons', 'expected buttons, got ' . $last['type']);
    ok(!in_array('LANG_EN', $last['ids'], true) && !in_array('LANG_HI', $last['ids'], true), 'no language buttons');
    contains(FakeWhatsApp::bodies(), 'Submit & Analyze', 'instructions should tell the user how to submit');
    notContains(FakeWhatsApp::bodies(), 'analyse automatically', 'instructions must not promise automatic analysis');
    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_COLLECTING, 'state should be collecting');
    ok(!isset($data['lang']), 'no language is stored');
});

t('no catalog message contains Hindi or a language switch', function () {
    $bodies = [];
    foreach (Messages::keys() as $key) {
        $bodies[] = Messages::t($key);
    }
    $all = implode("\n", $bodies);
    ok(preg_match('/[\x{0900}-\x{097F}]/u', $all) !== 1, 'Hindi characters must not appear in output');
    ok(!str_contains($all, 'choose your language'), 'no language prompt remains');
    ok(!str_contains(strtolower($all), 'hindi'), 'no Hindi copy remains');
});

t('a legacy lang_select session is migrated to collecting on the next text', function () {
    $env = env();
    $from = '15550000104';
    $env->store->set($from, [
        'from' => $from,
        'state' => Conversation::STATE_LANG_SELECT,
        'images' => [],
        'videos' => [],
        'text_lines' => [],
        'fields' => [],
        'expires_at' => time() + 3600,
    ]);

    send($env, mkText($from, 'MRP 1499'));
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'migrated to collecting');
});

// ---------------------------------------------------------------- collecting

echo "— batched collection\n";

t('images and free text may arrive in any order and are batched', function () {
    $env = env();
    $from = '15550000201';
    startEn($env, $from);
    send($env, mkImage($from, 'A1'));
    send($env, mkText($from, 'MRP 200'));
    send($env, mkText($from, 'A really nice watch'));
    send($env, mkImage($from, 'A2'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'should reach preview, got ' . $data['state']);
    ok(count($data['images']) === 2, 'expected 2 images');
    ok($data['fields']['mrp'] === '200', 'user price should win, got ' . ($data['fields']['mrp'] ?? 'null'));
    contains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'preview should be shown');
});

t('analyze button is ignored outside collecting state', function () {
    $env = env();
    $from = '15550000209';
    $data = reachPreview($env, $from);
    FakeWhatsApp::reset();
    send($env, mkInteractive($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'stale analyze button must not reset preview');
});

t('two photos in one webhook payload are acknowledged as two', function () {
    $env = env();
    $from = '15550000202';
    startEn($env, $from);
    $before = count(FakeWhatsApp::$sent);

    send($env, batchPayload(mkImage($from, 'B1'), mkImage($from, 'B2')));

    $new = array_slice(FakeWhatsApp::$sent, $before);
    ok(count($new) === 2, 'a burst must produce one progress notice and one acknowledgement, got ' . count($new));
    ok($new[0]['type'] === 'text', 'the progress notice must come first, got ' . $new[0]['type']);
    ok(str_contains($new[0]['body'], 'processing'), 'the progress notice must say it is processing, got: ' . $new[0]['body']);
    $ack = $new[1];
    ok($ack['type'] === 'buttons', 'photo ack must be buttons with analyze, got ' . $ack['type']);
    ok(in_array('ANALYZE', $ack['ids'], true), 'ack must include a Submit & Analyze button');
    ok(str_contains($ack['body'], 'Received 2 photo'), 'batch ack must report both photos, got: ' . $ack['body']);
});

t('acknowledgement count updates when a later payload adds a photo', function () {
    $env = env();
    $from = '15550000203';
    startEn($env, $from);

    send($env, mkImage($from, 'B1'));
    $afterImage = end(FakeWhatsApp::$sent);
    ok($afterImage['type'] === 'buttons', 'photo ack must be buttons with analyze, got ' . $afterImage['type']);
    ok(in_array('ANALYZE', $afterImage['ids'], true), 'ack must include a Submit & Analyze button');
    ok(str_contains($afterImage['body'], 'Received 1 photo'), 'ack should confirm receipt');

    $countAfterAck = count(FakeWhatsApp::$sent);
    send($env, mkText($from, 'note one'));
    ok(count(FakeWhatsApp::$sent) === $countAfterAck, 'text with no new photo must not re-acknowledge');

    send($env, mkImage($from, 'B2'));
    $afterSecond = end(FakeWhatsApp::$sent);
    ok(str_contains($afterSecond['body'], 'Received 2 photo'), 'second photo must update the count, got: ' . $afterSecond['body']);

    $countAfterSecond = count(FakeWhatsApp::$sent);
    send($env, mkText($from, 'note two'));
    ok(count(FakeWhatsApp::$sent) === $countAfterSecond, 'later text must not re-acknowledge');
});

t('one progress notice per photo burst, before the acknowledgement', function () {
    $env = env();
    $from = '15550000508';
    startEn($env, $from);
    $before = count(FakeWhatsApp::$sent);

    send($env, mkImage($from, 'Q1'));
    send($env, mkImage($from, 'Q2'));
    send($env, mkImage($from, 'Q3'));

    $new = array_slice(FakeWhatsApp::$sent, $before);
    $notices = array_values(array_filter(
        $new,
        static fn (array $m): bool => str_contains((string) ($m['body'] ?? ''), 'processing')
    ));
    ok(count($notices) === 1, 'three webhooks in one burst must produce exactly one notice, got ' . count($notices));
    ok(str_contains((string) ($new[0]['body'] ?? ''), 'processing'), 'the notice must be the first reply');
    ok(str_contains((string) (end($new)['body'] ?? ''), 'Received 3 photo'), 'the last ack must count all three');
});

t('ANALYZE without any photo is refused', function () {
    $env = env();
    $from = '15550000203';
    startEn($env, $from);
    finishAnalysis($env, $from);

    contains(FakeWhatsApp::bodies(), 'at least one product photo', 'should demand a photo');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting');
});

t('separate image events and text events are all folded into one analysis', function () {
    $env = env();
    $from = '15550000204';
    collect($env, $from, 'C', 2, null);
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'extra detail line'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
    ok(count($data['images']) === 2, 'two images stored');
    $sentText = (string) ($env->analyzer->lastFields['text'] ?? '');
    ok(str_contains($sentText, 'MRP 1499') && str_contains($sentText, 'extra detail line'), 'all text events reach the model, got: ' . $sentText);
    ok($env->analyzer->calls === 1, 'exactly one analysis for the batch, got ' . $env->analyzer->calls);
});

// ---------------------------------------------------------------- validating

echo "— missing info & validation\n";

t('missing title/description/price are asked before the preview', function () {
    $env = env();
    $from = '15550000301';
    $env->analyzer->payload['title'] = '';
    $env->analyzer->payload['description'] = '';
    startEn($env, $from);
    send($env, mkImage($from, 'D1'));
    finishAnalysis($env, $from);

    ok($env->store->get($from)['state'] === Conversation::STATE_CLARIFYING, 'should be clarifying');
    contains(FakeWhatsApp::bodies(), 'Product title', 'should ask for title');
    contains(FakeWhatsApp::bodies(), 'Product description', 'should ask for description');
    contains(FakeWhatsApp::bodies(), 'Selling price — send it like', 'should ask for selling price');
});

t('answering every clarifying question reaches the preview', function () {
    $env = env();
    $from = '15550000302';
    $env->analyzer->payload['title'] = '';
    $env->analyzer->payload['description'] = '';
    startEn($env, $from);
    send($env, mkImage($from, 'E1'));
    finishAnalysis($env, $from);

    send($env, mkText($from, 'Fancy Watch'));           // title
    send($env, mkText($from, 'Nice watch description')); // description
    send($env, mkText($from, '250'));                    // MRP (lenient)

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview, got ' . $data['state']);
    ok($data['fields']['mrp'] === '250', 'price should be 250, got ' . ($data['fields']['mrp'] ?? 'null'));
});

t('an invalid price answer is rejected and re-asked', function () {
    $env = env();
    $from = '15550000303';
    $env->analyzer->payload['title'] = '';
    $env->analyzer->payload['description'] = '';
    startEn($env, $from);
    send($env, mkImage($from, 'F1'));
    finishAnalysis($env, $from);
    send($env, mkText($from, 'Fancy Watch'));
    send($env, mkText($from, 'Nice description'));
    send($env, mkText($from, 'free of cost'));

    contains(FakeWhatsApp::bodies(), 'valid price', 'should reject the invalid price');
    ok($env->store->get($from)['state'] === Conversation::STATE_CLARIFYING, 'still clarifying');
});

t('SKU is not requested or shown in the preview', function () {
    $env = env();
    $from = '15550000304';
    $data = reachPreview($env, $from);

    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'preview without a SKU field');
    notContains(FakeWhatsApp::bodies(), 'SKU', 'preview must not contain a SKU field');
});

t('SKU is not sent to WooCommerce', function () {
    $env = env();
    $from = '15550000308';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(!array_key_exists('sku', $attempt['data'] ?? []), 'payload must not carry a SKU, got ' . json_encode($attempt['data'] ?? []));
});

t('no AI provenance label appears anywhere in the preview', function () {
    $env = env();
    $from = '15550000305';
    $env->analyzer->payload['generated_fields'] = ['title', 'description'];
    $data = reachPreview($env, $from);

    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
    notContains(FakeWhatsApp::bodies(), '(AI-generated)', 'no field may carry the tag');
    notContains(FakeWhatsApp::bodies(), 'AI-generated', 'the tag must be gone in any form');
    notContains(FakeWhatsApp::bodies(), 'written by the AI', 'no provenance warning either');
    contains(FakeWhatsApp::bodies(), 'Silver Chronograph Watch', 'the title is still shown');
});

t('inconsistencies reported by the AI are surfaced as warnings', function () {
    $env = env();
    $from = '15550000306';
    $env->analyzer->payload['inconsistencies'] = ['Title says silver but the image shows a gold watch'];
    $data = reachPreview($env, $from);

    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
    contains(FakeWhatsApp::bodies(), 'Title says silver but the image shows a gold watch', 'warning should be shown');
});

t('user-supplied facts override the AI suggestion', function () {
    $env = env();
    $from = '15550000307';
    $env->analyzer->payload['title'] = 'AI Title';
    startEn($env, $from);
    send($env, mkText($from, 'Title: My Own Title'));
    send($env, mkImage($from, 'H1'));
    send($env, mkText($from, 'MRP 1499'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['fields']['title'] === 'My Own Title', 'user title should win');
    ok($data['analysis']['title'] === 'My Own Title', 'analysis should carry user title');
    ok(!in_array('title', $data['analysis']['generated_fields'], true), 'title must not be marked AI-generated');
});

// ---------------------------------------------------------------- analysis

echo "— AI analysis\n";

t('analysis failure returns to collecting with a retryable message', function () {
    $env = env();
    $from = '15550000401';
    $env->analyzer->throwMessage = 'the AI request timed out';
    startEn($env, $from);
    send($env, mkImage($from, 'I1'));
    finishAnalysis($env, $from);

    contains(FakeWhatsApp::bodies(), 'AI analysis failed', 'should report the failure');
    contains(FakeWhatsApp::bodies(), 'the AI request timed out', 'should surface the reason');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'back to collecting for a retry');
});

t('category resolution runs after analysis against real categories', function () {
    $env = env();
    $from = '15550000402';
    $data = reachPreview($env, $from);

    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
    ok(($data['category']['id'] ?? null) === 5, 'the operator pick on "Watches" should attach id 5');
    ok(($data['category']['source'] ?? '') === 'operator', 'a human pick is operator-sourced');
    ok(!empty($data['category']['label']), 'category label should be present');
});

t('analysis never attaches a category by itself', function () {
    $env = env();
    $from = '15550000406';
    collect($env, $from, 'SUG');
    send($env, mkText($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'analysis must stop at the picker, got ' . $data['state']);
    ok(($data['category']['id'] ?? null) === null, 'no category id may be attached without a human pick');
    ok(($data['category']['source'] ?? '') === 'pending_pick', 'the row should say a pick is pending');
    ok((int) ($data['category_suggestion']['id'] ?? 0) === 5, 'Watches should still be offered as the closest match');
    ok((string) ($data['pending_questions'][0]['kind'] ?? '') === 'picker', 'the open question must be the picker');
    contains(FakeWhatsApp::bodies(), 'pick the category yourself', 'the picker prompt must be sent');
});

t('the Submit & Analyze button reaches preview and never reports action_not_allowed', function () {
    $env = env();
    $from = '15550000404';
    collect($env, $from, 'BTN');
    send($env, mkInteractive($from, 'ANALYZE'));
    pickCategory($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'button should analyse, got ' . $data['state']);
    ok($env->analyzer->calls === 1, 'analyzer should run once, got ' . $env->analyzer->calls);
    notContains(FakeWhatsApp::bodies(), 'can’t do that', 'a valid Analyze tap must not be rejected');
});

t('a duplicate Analyze tap while analysis is running is silent', function () {
    $env = env();
    $from = '15550000405';
    collect($env, $from, 'DUP');
    $data = $env->store->get($from);
    $data['state'] = Conversation::STATE_ANALYZING;
    $env->conv->save($from, $data);

    send($env, mkInteractive($from, 'ANALYZE'));

    ok($env->analyzer->calls === 0, 'a duplicate tap must not start a second analysis');
    notContains(FakeWhatsApp::bodies(), 'can’t do that', 'a duplicate tap must not produce an error');
    ok($env->store->get($from)['state'] === Conversation::STATE_ANALYZING, 'state should stay analyzing');
});

t('the real store taxonomy is passed to the model as hints', function () {
    $env = env();
    $from = '15550000403';
    reachPreview($env, $from);

    ok($env->analyzer->lastHints !== [], 'taxonomy hints should be sent to the analyzer');
    $labels = array_column($env->analyzer->lastHints, 'label');
    ok(in_array('Watches', $labels, true), 'store category should be hinted, got ' . json_encode($labels));
});

t('Analyzer::analyze retries once on malformed output then succeeds', function () {
    $good = json_encode(defaultPayload());
    $analyzer = new ScriptedAnalyzer(['this is not json at all', $good]);
    $result = $analyzer->analyze([['mime' => 'image/jpeg', 'base64' => 'AA==']], []);

    ok($result['title'] === 'Silver Chronograph Watch', 'should recover on the second attempt');
    ok(count($analyzer->calls) === 2, 'should have called the model twice, got ' . count($analyzer->calls));
});

t('Analyzer::analyze gives up after the bounded retry budget', function () {
    $analyzer = new ScriptedAnalyzer(['not json', 'still not json']);
    try {
        $analyzer->analyze([['mime' => 'image/jpeg', 'base64' => 'AA==']], []);
        throw new \RuntimeException('expected analyze() to throw');
    } catch (\RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'not valid JSON'), 'got: ' . $e->getMessage());
        ok(count($analyzer->calls) === 2, 'bounded to 2 attempts, got ' . count($analyzer->calls));
    }
});

t('Analyzer::validate rejects output with neither title nor description', function () {
    $empty = json_encode(['description' => '', 'title' => '']);
    $analyzer = new ScriptedAnalyzer([$empty, $empty]);
    try {
        $analyzer->analyze([['mime' => 'image/jpeg', 'base64' => 'AA==']], []);
        throw new \RuntimeException('expected analyze() to throw');
    } catch (\RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'title and description'), 'got: ' . $e->getMessage());
    }
});

t('the AI cannot inject a price when the user supplied none', function () {
    $invented = json_encode([
        'title' => 'Mystery Watch',
        'description' => 'A watch with a metal case.',
        'category' => 'Watches',
        'mrp' => '999',
        'sale_price' => '799',
    ]);
    $analyzer = new ScriptedAnalyzer([$invented]);
    $result = $analyzer->analyze([['mime' => 'image/jpeg', 'base64' => 'AA==']], []);

    ok($result['mrp'] === '', 'invented MRP must be discarded, got ' . var_export($result['mrp'], true));
    ok($result['sale_price'] === '', 'invented sale price must be discarded');
    ok(in_array('price_not_invented', $result['missing_info'], true), 'the discarded price should be recorded');
});

// ---------------------------------------------------------------- ai fallback

echo "— AI model fallback\n";

/** @param array<int, \GuzzleHttp\Psr7\Response> $specs */
function stubHttp(array $specs, ?array &$seen = null): \GuzzleHttp\Client
{
    $seen = [];
    $queue = $specs;
    $handler = static function ($request, array $options) use (&$queue, &$seen) {
        $seen[] = (string) $request->getUri();
        $next = array_shift($queue);
        if ($next === null) {
            return \GuzzleHttp\Promise\Create::rejectionFor(new \RuntimeException('stub exhausted'));
        }

        return \GuzzleHttp\Promise\Create::promiseFor($next);
    };

    return new \GuzzleHttp\Client(['handler' => $handler]);
}

function geminiPayloadJson(string $title): string
{
    return (string) json_encode([
        'candidates' => [[
            'content' => ['parts' => [['text' => (string) json_encode([
                'title' => $title,
                'description' => 'A product derived from the image.',
                'category' => 'Chairs',
            ])]]],
        ]],
    ]);
}

t('a 503 on the primary model transparently falls back to the next model', function () {
    $seen = [];
    $client = stubHttp([
        new \GuzzleHttp\Psr7\Response(503, [], '{"error":{"message":"This model is currently experiencing high demand."}}'),
        new \GuzzleHttp\Psr7\Response(200, [], geminiPayloadJson('Fallback Chair')),
    ], $seen);

    $analyzer = new HttpStubAnalyzer('gemini-3.5-flash-lite', ['gemini-3.8-flash'], $client);
    $result = $analyzer->analyze([], []);

    ok($result['title'] === 'Fallback Chair', 'should use the fallback model output');
    ok(count($seen) === 2, 'expected 2 model calls, got ' . count($seen));
    ok(str_contains($seen[0], 'gemini-3.5-flash-lite'), 'first call should hit the primary');
    ok(str_contains($seen[1], 'gemini-3.8-flash'), 'second call should hit the fallback');
});

t('a 400 is not retried against fallback models', function () {
    $seen = [];
    $client = stubHttp([
        new \GuzzleHttp\Psr7\Response(400, [], '{"error":{"message":"bad request"}}'),
        new \GuzzleHttp\Psr7\Response(400, [], '{"error":{"message":"bad request"}}'),
    ], $seen);

    $analyzer = new HttpStubAnalyzer('gemini-3.5-flash-lite', ['gemini-3.8-flash'], $client);
    try {
        $analyzer->analyze([], []);
        throw new \RuntimeException('expected analyze() to throw');
    } catch (\RuntimeException $e) {
        ok(str_contains($e->getMessage(), '400'), 'got: ' . $e->getMessage());
        ok(array_filter($seen, static fn (string $u): bool => str_contains($u, 'gemini-3.8-flash')) === [], 'fallback must not be tried on a 400');
    }
});

t('the error names every model only after all are exhausted', function () {
    $seen = [];
    $client = stubHttp([
        new \GuzzleHttp\Psr7\Response(503, [], '{"error":{"message":"busy"}}'),
        new \GuzzleHttp\Psr7\Response(503, [], '{"error":{"message":"busy"}}'),
        new \GuzzleHttp\Psr7\Response(503, [], '{"error":{"message":"busy"}}'),
        new \GuzzleHttp\Psr7\Response(503, [], '{"error":{"message":"busy"}}'),
    ], $seen);

    $analyzer = new HttpStubAnalyzer('gemini-3.5-flash-lite', ['gemini-3.8-flash'], $client);
    try {
        $analyzer->analyze([], []);
        throw new \RuntimeException('expected analyze() to throw');
    } catch (\RuntimeException $e) {
        ok(str_contains($e->getMessage(), '503'), 'should report the underlying status: ' . $e->getMessage());
        ok(str_contains($e->getMessage(), 'gemini-3.5-flash-lite') && str_contains($e->getMessage(), 'gemini-3.8-flash'), 'error should name both models');
    }
});

// ---------------------------------------------------------------- categories

echo "— category matching\n";

t('an unclear AI category is suggested from the product copy but never attached', function () {
    $env = env();
    $from = '15550000501';
    $env->analyzer->payload['category'] = 'Nonexistent Thing';
    startEn($env, $from);
    send($env, mkImage($from, 'J1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'must wait for a pick, got ' . $data['state']);
    ok(($data['category']['id'] ?? null) === null, 'no id may be attached automatically, got ' . json_encode($data['category']));
    ok((int) ($data['category_suggestion']['id'] ?? 0) === 5, 'watch copy should suggest Watches id 5, got ' . json_encode($data['category_suggestion']));
    ok(($data['category_suggestion']['label'] ?? '') === 'Watches', 'the suggestion must carry the real label');
    contains(FakeWhatsApp::bodies(), 'Closest match: Watches', 'the hint is shown, not applied');

    pickCategory($env, $from);
    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the pick reaches the preview');
    ok(($data['category']['id'] ?? null) === 5, 'the operator pick attaches id 5');
    ok(FakeProducts::categoryAttempts() === [], 'no category must be created');
});

t('a partial head-noun mention is offered as a hint and picked by number', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 7, 'name' => 'Wrist Watches', 'parent' => 0],
    ];
    $from = '15550000506';
    $env->analyzer->payload['category'] = 'Nonexistent Thing';
    $env->analyzer->payload['category_path'] = '';
    $env->analyzer->payload['title'] = 'Silver Chronograph';
    $env->analyzer->payload['short_description'] = '';
    $env->analyzer->payload['description'] = 'A silver chronograph watch with a black dial.';
    $env->analyzer->payload['tags'] = ['chronograph', 'silver'];
    $env->analyzer->payload['keywords'] = [];
    startEn($env, $from);
    send($env, mkImage($from, 'W1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'a pick is always required, got ' . $data['state']);
    ok(($data['category']['id'] ?? null) === null, 'nothing is attached before the pick');
    ok((int) ($data['category_suggestion']['id'] ?? 0) === 7, 'Wrist Watches must be the hint, got ' . json_encode($data['category_suggestion']));

    send($env, mkText($from, '1'));
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 7, 'the picked category must be attached, got ' . json_encode($data['category']));
});

t('the description alone drives the suggestion, and the pick attaches it', function () {
    $env = env();
    $from = '15550000502';
    $env->analyzer->payload['category'] = 'Nonexistent Thing';
    $env->analyzer->payload['category_path'] = '';
    $env->analyzer->payload['title'] = 'Silver Chronograph';
    $env->analyzer->payload['short_description'] = '';
    $env->analyzer->payload['description'] = 'A silver stainless steel chronograph watch with a black dial.';
    $env->analyzer->payload['tags'] = ['silver', 'chronograph'];
    $env->analyzer->payload['keywords'] = ['black dial'];
    startEn($env, $from);
    send($env, mkImage($from, 'K1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok((int) ($data['category_suggestion']['id'] ?? 0) === 5, 'description mention of "watch" should suggest Watches, got ' . json_encode($data['category_suggestion']));
    ok(($data['category']['id'] ?? null) === null, 'the suggestion is not attached');

    pickCategory($env, $from);
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 5, 'the pick attaches Watches');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
});

t('duplicate leaf names are disambiguated by full path', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Wallets', 'parent' => 20],
        ['id' => 30, 'name' => 'Womens', 'parent' => 0],
        ['id' => 31, 'name' => 'Wallets', 'parent' => 30],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/tax.json', 900, false);

    $mens = $cats->resolveTyped('Mens > Wallets');
    $womens = $cats->resolveTyped('womens/wallets');
    ok(($mens['id'] ?? null) === 21, 'Mens > Wallets should be id 21, got ' . json_encode($mens));
    ok(($womens['id'] ?? null) === 31, 'Womens > Wallets should be id 31, got ' . json_encode($womens));
    ok(($womens['label'] ?? '') === 'Womens > Wallets', 'full path should be the label');
});

t('a store category name is not forced into a gendered branch without evidence', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Wallets', 'parent' => 20],
        ['id' => 30, 'name' => 'Womens', 'parent' => 0],
        ['id' => 31, 'name' => 'Wallets', 'parent' => 30],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/tax2.json', 900, false);
    $analysis = ['category' => 'Wallets', 'category_path' => '', 'title' => 'Wallets', 'keywords' => [], 'tags' => []];

    $unknown = $cats->matchProduct($analysis, Audience::UNKNOWN, 0.72);
    ok($unknown === null, 'unknown audience must not auto-attach a gendered category, got ' . json_encode($unknown));

    $women = $cats->matchProduct($analysis, Audience::WOMEN, 0.72);
    ok(($women['id'] ?? null) === 31, 'a confirmed women audience should resolve to Womens > Wallets, got ' . json_encode($women));
});

t('automatic assignment asks instead of guessing when only gendered branches match', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 1, 'name' => 'Uncategorized', 'parent' => 0],
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Wallets', 'parent' => 20],
        ['id' => 30, 'name' => 'Womens', 'parent' => 0],
        ['id' => 31, 'name' => 'Wallets', 'parent' => 30],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/tax3.json', 900, false);
    $analysis = ['category' => 'Wallets', 'category_path' => '', 'title' => 'Wallets', 'description' => 'A leather wallet.', 'keywords' => [], 'tags' => []];

    $unknown = $cats->autoAssign($analysis, Audience::UNKNOWN);
    ok($unknown === null, 'unknown audience must not guess between Mens and Womens, got ' . json_encode($unknown));

    $men = $cats->autoAssign($analysis, Audience::MEN);
    ok(($men['id'] ?? null) === 21, 'confirmed men audience should pick Mens > Wallets, got ' . json_encode($men));
});

t('a unique gendered category name is still an exact match without an audience', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
        ['id' => 41, 'name' => 'Clothing', 'parent' => 40],
        ['id' => 42, 'name' => 'Saree', 'parent' => 41],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/saree-tax.json', 900, false);
    $analysis = ['category' => 'Saree', 'category_path' => '', 'title' => 'Banarasi Saree', 'description' => 'A silk saree.', 'keywords' => [], 'tags' => []];

    $match = $cats->autoAssign($analysis, Audience::UNKNOWN);
    ok(($match['id'] ?? null) === 42, 'a unique exact name must not be vetoed by audience, got ' . json_encode($match));
    ok(($match['label'] ?? '') === 'Womens > Clothing > Saree', 'full path should be shown');
});

t('an unmatched product still gets the picker, with no guess attached', function () {
    $env = env();
    $from = '15550000507';
    FakeProducts::$categories = [
        ['id' => 5, 'name' => 'Watches', 'parent' => 0],
        ['id' => 9, 'name' => 'Bags', 'parent' => 0],
        ['id' => 12, 'name' => 'Speakers', 'parent' => 0],
    ];
    $env->analyzer->payload['category'] = 'Nonexistent Thing';
    $env->analyzer->payload['category_path'] = '';
    $env->analyzer->payload['title'] = 'Mystery Object';
    $env->analyzer->payload['short_description'] = '';
    $env->analyzer->payload['description'] = 'An unidentified object.';
    $env->analyzer->payload['keywords'] = [];
    $env->analyzer->payload['tags'] = [];
    startEn($env, $from);
    send($env, mkImage($from, 'P1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'must ask instead of previewing, got ' . $data['state']);
    ok(($data['category']['id'] ?? null) === null, 'no category id may be guessed');
    contains(FakeWhatsApp::bodies(), 'Last step', 'the picker prompt must be sent');
    contains(FakeWhatsApp::bodies(), '1. Bags', 'the top level of the real tree is listed');

    send($env, mkText($from, '3'));
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 5, 'the third root (Watches) must be attached, got ' . json_encode($data['category']));
    ok(($data['category']['source'] ?? '') === 'operator', 'an explicit pick is operator-confirmed');
});

t('a chair can use the broad Furniture category when the AI names a missing child', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 1, 'name' => 'Uncategorized', 'parent' => 0],
        ['id' => 12, 'name' => 'Furniture', 'parent' => 0],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/chair-tax.json', 900, false);
    $analysis = [
        'category' => 'Chairs',
        'category_path' => 'Home > Furniture > Chairs',
        'title' => 'Wooden Dining Chair',
        'short_description' => 'A wooden chair for the dining table.',
        'description' => 'A wooden dining chair with a curved backrest.',
        'keywords' => ['chair', 'wooden'],
        'tags' => ['dining'],
    ];

    $match = $cats->autoAssign($analysis, Audience::UNKNOWN);
    ok(($match['id'] ?? null) === 12, 'chair should resolve to Furniture id 12, got ' . json_encode($match));
    ok(($match['label'] ?? '') === 'Furniture', 'real broad category label should be shown');
    ok(($match['reason'] ?? '') === 'path-loose', 'the closest path fragment should be recorded');
    ok(FakeProducts::categoryAttempts() === [], 'no category must be created');
});

t('a broad family keyword can rescue a chair with no usable category path', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 1, 'name' => 'Uncategorized', 'parent' => 0],
        ['id' => 12, 'name' => 'Furniture', 'parent' => 0],
    ];
    $cats = new CategoryService($env->products, $env->dir . '/chair-keyword-tax.json', 900, false);
    $analysis = [
        'category' => 'Chair',
        'category_path' => '',
        'title' => 'Wooden Dining Chair',
        'description' => 'A wooden dining chair with a curved backrest.',
        'keywords' => ['chair', 'seating', 'furniture'],
        'tags' => ['dining'],
    ];

    $match = $cats->autoAssign($analysis, Audience::UNKNOWN);
    ok(($match['id'] ?? null) === 12, 'the broad keyword should resolve to Furniture id 12, got ' . json_encode($match));
});

t('prompt hints expose root categories before the limit', function () {
    $env = env();
    $flat = [['id' => 1, 'name' => 'Catalog', 'parent' => 0]];
    for ($i = 0; $i < 60; $i++) {
        $flat[] = ['id' => 100 + $i, 'name' => 'Shelf ' . $i, 'parent' => 1];
    }
    $flat[] = ['id' => 2, 'name' => 'Furniture', 'parent' => 0];
    FakeProducts::$categories = $flat;
    $cats = new CategoryService($env->products, $env->dir . '/hint-tax.json', 900, false);

    $hints = $cats->taxonomy()->flattenForPrompt(10);
    $labels = array_column($hints, 'label');
    ok(in_array('Furniture', $labels, true), 'Furniture should be hinted even with many leaves, got ' . json_encode($labels));
});

t('category API failure keeps the preview moving without inventing an id', function () {
    $env = env();
    $from = '15550000503';
    FakeProducts::$categoriesThrow = true;
    startEn($env, $from);
    send($env, mkImage($from, 'L1'));
    send($env, mkText($from, 'MRP 1499'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'must not block on a category question, got ' . $data['state']);
    ok(!empty($data['category']['skipped']), 'category should be skipped when the API is down');
    ok(($data['category']['id'] ?? null) === null, 'no invented category id');
    notContains(FakeWhatsApp::bodies(), 'fetch the store', 'should not ask for a category pick');

    // A typed name is kept, but still cannot become an id while the API is down.
    send($env, mkText($from, 'Category: Watches'));
    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview with typed name');
    contains(FakeWhatsApp::bodies(), 'was not found in the store', 'preview should warn before any creation');
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(($attempt['data']['category_id'] ?? null) === null, 'product should carry no category id');
    ok(FakeProducts::categoryAttempts() === [], 'API failure must not trigger category creation');
});

t('an empty store taxonomy never shows an empty picker', function () {
    $env = env();
    $from = '15550000513';
    FakeProducts::$categories = [];
    startEn($env, $from);
    send($env, mkImage($from, 'E1'));
    send($env, mkText($from, 'MRP 1499'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'must not block on a category question, got ' . $data['state']);
    ok(!empty($data['category']['skipped']), 'category should be skipped when the store has none');
    ok(($data['category']['source'] ?? '') === 'empty', 'source should record an empty taxonomy, got ' . json_encode($data['category']['source'] ?? null));
    ok(($data['category']['id'] ?? null) === null, 'no invented category id');
    notContains(FakeWhatsApp::bodies(), 'pick the category yourself', 'must not offer a picker with nothing to pick');
});

t('HTML-encoded store category names are decoded for display and matching', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 30, 'name' => 'Art &amp; Posters', 'parent' => 0],
    ];
    $cats = $env->cats->all();
    ok($cats !== null && $cats[0]['name'] === 'Art & Posters', 'name should be decoded, got ' . json_encode($cats[0]['name'] ?? null));
    $m = $env->cats->match('Art & Posters', $cats);
    ok(($m['id'] ?? null) === 30, 'user-typed "Art & Posters" should match the decoded name, got ' . json_encode($m));
});

t('a typed category overrides automatic assignment', function () {
    $env = env();
    $from = '15550000504';
    startEn($env, $from);
    send($env, mkImage($from, 'M1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'Category: Bags'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 9, 'typed Bags should win over the watch auto-match, got ' . json_encode($data['category']));
    ok(($data['category']['source'] ?? '') === 'typed', 'typed category should be marked typed');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview');
});

t('typing Category: NONE skips the category without a prompt', function () {
    $env = env();
    $from = '15550000505';
    startEn($env, $from);
    send($env, mkImage($from, 'N1'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'Category: NONE'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview, got ' . $data['state']);
    ok(!empty($data['category']['skipped']), 'category should be marked skipped');
    ok(($data['category']['id'] ?? null) === null, 'no category id');
});

t('CategoryService never creates categories unless explicitly enabled', function () {
    $env = env();
    ok($env->cats->maybeCreate('Brand New') === null, 'creation is disabled by default');
    ok(FakeProducts::categoryAttempts() === [], 'no create call when disabled');

    $open = new CategoryService($env->products, $env->dir . '/cat-open.json', 900, true);
    $created = $open->maybeCreate('Brand New', 5);
    ok(($created['parent'] ?? 0) === 5, 'parent id should be forwarded');
    ok(count(FakeProducts::categoryAttempts()) === 1, 'one explicit create');
});

// ---------------------------------------------------------------- images

echo "— image handling\n";

t('a corrupt image is rejected and not added', function () {
    $env = env();
    $from = '15550000601';
    startEn($env, $from);
    FakeWhatsApp::$forceBytes = 'this is not a jpeg';
    send($env, mkImage($from, 'N1'));

    contains(FakeWhatsApp::bodies(), 'corrupt or unsupported', 'should reject the image');
    ok($env->store->get($from)['images'] === [], 'image must not be stored');
});

t('an oversized image is rejected with a size hint', function () {
    $env = env(['max_image_bytes' => 10]);
    $from = '15550000602';
    startEn($env, $from);
    send($env, mkImage($from, 'O1'));

    contains(FakeWhatsApp::bodies(), 'larger than', 'should mention the size limit');
    ok($env->store->get($from)['images'] === [], 'image must not be stored');
});

t('an unsupported mime type is rejected', function () {
    $env = env();
    $from = '15550000603';
    startEn($env, $from);
    send($env, mkImage($from, 'P1', 'application/pdf'));

    contains(FakeWhatsApp::bodies(), 'corrupt or unsupported', 'should reject the mime');
    ok($env->store->get($from)['images'] === [], 'image must not be stored');
});

t('a failed media download is reported and leaves the flow intact', function () {
    $env = env();
    $from = '15550000604';
    startEn($env, $from);
    FakeWhatsApp::$failDownloadIds = ['Q1'];
    send($env, mkImage($from, 'Q1'));

    contains(FakeWhatsApp::bodies(), 're-send that photo', 'should report the download failure');
    ok($env->store->get($from)['images'] === [], 'no image stored');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting');
});

t('the configured image cap is enforced', function () {
    $env = env(['max_images' => 1]);
    $from = '15550000605';
    startEn($env, $from);
    send($env, mkImage($from, 'R1'));
    send($env, mkImage($from, 'R2'));

    contains(FakeWhatsApp::bodies(), 'Maximum 1 photo', 'should report the cap');
    ok(count($env->store->get($from)['images']) === 1, 'only one image stored');
});

t('a repeated media id is ignored without downloading twice', function () {
    $env = env();
    $from = '15550000606';
    startEn($env, $from);
    $msg = mkImage($from, 'SAME1');
    send($env, $msg);
    send($env, $msg);

    ok(count($env->store->get($from)['images']) === 1, 'one image stored');
    ok(count(FakeWhatsApp::$downloads) === 1, 'media downloaded once');
});

t('the same photo under a new media id is deduplicated by content hash', function () {
    $env = env();
    $from = '15550000607';
    startEn($env, $from);
    FakeWhatsApp::$byteOverrides['DUP2'] = FakeWhatsApp::jpegFor('DUP1');
    send($env, mkImage($from, 'DUP1'));
    send($env, mkImage($from, 'DUP2'));

    contains(FakeWhatsApp::bodies(), 'already in this product', 'should report the duplicate');
    ok(count($env->store->get($from)['images']) === 1, 'duplicate content must not be stored twice');
});

t('gallery order is preserved and the first image stays featured', function () {
    $env = env();
    $from = '15550000608';
    $data = reachPreview($env, $from, 'ORD', 3);
    ok(array_column($data['images'], 'media_id') === ['ORD1', 'ORD2', 'ORD3'], 'order must be preserved');
    ok($env->analyzer->lastImageCount === 3, 'all three images should reach the AI, got ' . $env->analyzer->lastImageCount);

    send($env, mkInteractive($from, act('DRAFT', $data)));
    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(str_starts_with((string) ($attempt['first_image'] ?? ''), 'ORD1'), 'first image should be featured, got ' . ($attempt['first_image'] ?? 'null'));
    ok(($attempt['images'] ?? 0) === 3, 'all three images should be sent');
});

t('a new photo after the preview returns the product to collection', function () {
    $env = env();
    $from = '15550000609';
    $data = reachPreview($env, $from, 'ADD', 1);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'preview first');

    send($env, mkImage($from, 'ADD2'));
    $after = $env->store->get($from);
    ok($after['state'] === Conversation::STATE_COLLECTING, 'new photo must invalidate the preview');
    ok(count($after['images']) === 2, 'both photos kept');

    $env->handler->tick(true);
    $final = $env->store->get($from);
    ok($final['state'] === Conversation::STATE_PREVIEW_READY, 're-analysis should rebuild the preview');
    ok(count($final['images']) === 2, 'gallery preserved through re-analysis');
});

t('an operator category pick survives re-analysis', function () {
    $env = env();
    $from = '15550000612';
    $data = reachPreview($env, $from, 'CAT', 1);
    ok(($data['category']['id'] ?? null) === 5, 'first pass should be the picked Watches');

    $env->analyzer->payload['category'] = 'Bags';
    $env->analyzer->payload['title'] = 'Leather Tote Bag';
    $env->analyzer->payload['description'] = 'A brown leather tote bag with a zip.';
    $env->analyzer->payload['tags'] = ['bag', 'leather'];
    send($env, mkImage($from, 'CAT2'));
    $env->handler->tick(true);

    $final = $env->store->get($from);
    ok(($final['category']['id'] ?? null) === 5, 'a human pick is sticky — re-analysis must not silently replace it, got ' . json_encode($final['category']));
});

t('two senders never merge their images', function () {
    $env = env();
    $a = '15550000610';
    $b = '15550000611';
    startEn($env, $a);
    startEn($env, $b);
    send($env, mkImage($a, 'ONLYA'));
    send($env, mkImage($b, 'ONLYB'));

    ok(array_column($env->store->get($a)['images'], 'media_id') === ['ONLYA'], 'A keeps only its own image');
    ok(array_column($env->store->get($b)['images'], 'media_id') === ['ONLYB'], 'B keeps only its own image');
});

// ---------------------------------------------------- media intake recovery

echo "— media intake recovery\n";

t('a stuck analysis no longer blocks photos that arrive afterwards', function () {
    $env = env();
    $from = '15550000630';
    startEn($env, $from);

    $data = $env->store->get($from);
    $data['state'] = Conversation::STATE_ANALYZING;
    $data['analyzing_at'] = time() - 3600;
    $env->conv->save($from, $data);

    send($env, mkImage($from, 'STALE1'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_COLLECTING, 'stale ANALYZING must recover, got ' . $data['state']);
    ok(array_column($data['images'], 'media_id') === ['STALE1'], 'the photo must be accepted after recovery');
    ok((int) ($data['analyzing_at'] ?? 0) === 0, 'the stale marker must be cleared');
});

t('a journaled message from a dead worker is retried by the cron tick', function () {
    $env = env();
    $from = '15550000631';
    startEn($env, $from);

    $id = 'wb-dead-1';
    $message = ['from' => $from, 'id' => $id, 'type' => 'image', 'image' => ['id' => 'DEADIMG', 'mime_type' => 'image/jpeg']];
    $env->store->set('inbox:' . $id, [
        '__inbox' => true,
        'message' => $message,
        'from' => $from,
        'at' => time() - 120,
        'attempts' => 0,
    ]);
    $env->store->set('msg:' . $id, ['status' => 'processing', 'at' => time() - 120]);

    $env->handler->tick(false);

    $data = $env->store->get($from);
    ok(array_column($data['images'], 'media_id') === ['DEADIMG'], 'the journaled photo must be recovered');
    ok($env->store->get('inbox:' . $id) === null, 'the inbox entry must be cleared after success');
    ok(($env->store->get('msg:' . $id)['status'] ?? '') === 'done', 'the message must be marked done');
});

// ------------------------------------------------------------ retailer tag

echo "— retailer tag\n";

t('the retailer tag is asked after the category is locked in', function () {
    $env = env();
    $from = '15550000640';
    collect($env, $from, 'RTAG', 1);
    send($env, mkInteractive($from, 'ANALYZE'));
    pickCategory($env, $from, null, false);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'the tag step must wait for an answer');
    ok(($data['pending_questions'][0]['field'] ?? '') === 'retailer_tag', 'the tag question must be next');
    contains(FakeWhatsApp::bodies(), 'Enter the retailer TAG', 'the prompt must ask for the tag');
});

t('a typed retailer tag reaches the preview alongside the AI tags', function () {
    $env = env();
    $from = '15550000641';
    collect($env, $from, 'RTAG2', 1);
    send($env, mkInteractive($from, 'ANALYZE'));
    pickCategory($env, $from, null, false);
    send($env, mkText($from, 'wb glr 44'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must appear after the tag');
    ok($data['retailer_tag'] === 'wb glr 44', 'the typed tag must be stored');
    contains(FakeWhatsApp::bodies(), 'Tags: watch, chronograph, silver', 'the preview must show the AI tags separately');
    contains(FakeWhatsApp::bodies(), 'Retailer tag: wb glr 44', 'the preview must label the retailer tag');

    send($env, mkInteractive($from, act('PUBLISH', $data)));
    $attempts = FakeProducts::productAttempts();
    ok(count($attempts) === 1, 'one product must be created');
    ok(($attempts[0]['data']['tags'] ?? null) === ['watch', 'chronograph', 'silver'], 'only the AI tags go into the WooCommerce tag list');
    ok(($attempts[0]['data']['retailer_tag'] ?? null) === 'wb glr 44', 'the retailer tag must be sent as its own field');
});

t('skipping the retailer tag leaves only the AI tags', function () {
    $env = env();
    $from = '15550000642';
    collect($env, $from, 'RTAG3', 1);
    send($env, mkInteractive($from, 'ANALYZE'));
    pickCategory($env, $from, null, false);
    send($env, mkText($from, 'SKIP'));

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'skipping must continue to the preview');
    ok($data['retailer_tag'] === '' && !empty($data['retailer_tag_skipped']), 'the skip must be recorded');

    send($env, mkInteractive($from, act('PUBLISH', $env->store->get($from))));
    $attempts = FakeProducts::productAttempts();
    ok(($attempts[0]['data']['tags'] ?? null) === ['watch', 'chronograph', 'silver'], 'the AI tags must still be sent when skipped');
    ok(($attempts[0]['data']['retailer_tag'] ?? null) === '', 'the retailer tag must stay empty when skipped');
});

t('TAG: can set or clear the retailer tag while editing', function () {
    $env = env();
    $from = '15550000643';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('EDIT', $data)));
    send($env, mkText($from, 'TAG: WB GLR 44'));
    ok($env->store->get($from)['retailer_tag'] === 'WB GLR 44', 'TAG: must set the retailer tag');

    send($env, mkText($from, 'DONE'));
    contains(FakeWhatsApp::bodies(), 'Retailer tag: WB GLR 44', 'the rebuilt preview must show it as its own field');

    send($env, mkInteractive($from, act('EDIT', $env->store->get($from))));
    send($env, mkText($from, 'TAG: SKIP'));
    ok($env->store->get($from)['retailer_tag'] === '', 'TAG: SKIP must clear it');
});

t('the retailer tag is stored as its own WooCommerce meta field', function () {
    ScriptedProducts::reset();
    $posts = [];
    ScriptedProducts::$handler = function (string $method, string $path, array $options) use (&$posts) {
        if ($method === 'POST' && ($path === 'products' || $path === 'products/901')) {
            $posts[] = $options['json'];
            return [
                'id' => 901,
                'status' => $path === 'products' ? 'draft' : 'publish',
                'permalink' => 'https://store.test/product/retailer/',
                'meta_data' => [],
            ];
        }
        throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
    };

    $svc = new ScriptedProducts();
    $svc->createProduct([
        'title' => 'Retailer Watch',
        'description' => 'x',
        'tags' => ['watch'],
        'retailer_tag' => 'WB GLR 44',
    ], [], 'draft');

    $meta = array_column($posts[0]['meta_data'] ?? [], 'value', 'key');
    ok(($meta['_wa_retailer_tag'] ?? null) === 'WB GLR 44', 'create must store the retailer tag meta');
    ok(($posts[0]['tags'][0]['name'] ?? null) === 'watch', 'create must not put the retailer tag in the tag list');

    $svc->updateProduct(901, ['retailer_tag' => 'WB GLR 44'], 'publish');
    $meta = array_column($posts[1]['meta_data'] ?? [], 'value', 'key');
    ok(($meta['_wa_retailer_tag'] ?? null) === 'WB GLR 44', 'update must keep the retailer tag meta');

    $svc->updateProduct(901, ['retailer_tag' => ''], 'publish');
    $meta = array_column($posts[2]['meta_data'] ?? [], 'value', 'key');
    ok(array_key_exists('_wa_retailer_tag', $meta) && $meta['_wa_retailer_tag'] === '', 'clearing must empty the retailer tag meta');
});

// --------------------------------------------------------------------- CMS

echo "— CMS handoff\n";

t('CMS mode saves the analysed submission without creating a WooCommerce product', function () {
    $cms = new FakeCms();
    $env = env(['cms_mode' => true, 'cms' => $cms]);
    $from = '15550000700';
    collect($env, $from, 'CMSH', 1);

    send($env, mkText($from, 'ANALYZE'));

    ok(count(FakeCms::$intakes) === 1, 'exactly one CMS intake must be sent');
    ok(count(FakeCms::$media) === 1, 'the photo must be sent to the CMS');
    ok(preg_match('/^[A-F0-9]{8}$/', FakeCms::$intakes[0]['ref']) === 1, 'the intake must carry a stable ref');
    ok(FakeCms::$intakes[0]['title'] === 'Silver Chronograph Watch', 'the AI title must reach the CMS');
    ok(FakeCms::$intakes[0]['ai_tags'] === ['watch', 'chronograph', 'silver'], 'AI tags must reach the CMS');
    ok(FakeCms::$intakes[0]['mrp'] === '1499', 'the normalized price must reach the CMS');
    ok(count(FakeProducts::productAttempts()) === 0, 'the bot must not publish in CMS mode');
    contains(FakeWhatsApp::bodies(), 'Saved to CMS · Ref #', 'the sender must get the CMS reference');
    notContains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'no publish preview may be shown');
    ok(($env->conv->get($from)['state'] ?? '') === Conversation::STATE_IDLE, 'the session must reset after a successful handoff');
});

t('CMS mode does not ask for a category or retailer tag', function () {
    $env = env(['cms_mode' => true, 'cms' => new FakeCms()]);
    $from = '15550000701';
    collect($env, $from, 'CMSQ', 1);

    send($env, mkText($from, 'ANALYZE'));

    notContains(FakeWhatsApp::bodies(), 'pick the category yourself', 'no category picker in CMS mode');
    notContains(FakeWhatsApp::bodies(), 'retailer TAG', 'no retailer-tag prompt in CMS mode');
    ok(count(FakeCms::$intakes) === 1, 'the submission must still reach the CMS');
});

t('a failed CMS save is retryable with the same ref', function () {
    $cms = new FakeCms();
    $env = env(['cms_mode' => true, 'cms' => $cms]);
    FakeCms::$failIntake = true;
    $from = '15550000702';
    collect($env, $from, 'CMSR', 1);

    send($env, mkText($from, 'ANALYZE'));
    $failed = $env->store->get($from);
    ok(($failed['state'] ?? '') === Conversation::STATE_PREVIEW_READY, 'a failed handoff must keep the session for retry');
    ok(($failed['last_action'] ?? '') === 'cms_handoff', 'the retry action must be recorded');
    contains(FakeWhatsApp::bodies(), 'simulated CMS outage', 'the failure reason must be surfaced');

    FakeCms::$failIntake = false;
    send($env, mkText($from, 'RETRY'));

    ok(count(FakeCms::$intakes) === 1, 'the retry must create one intake');
    contains(FakeWhatsApp::bodies(), 'Saved to CMS · Ref #', 'the retry must confirm the saved ref');
    ok(($env->conv->get($from)['state'] ?? '') === Conversation::STATE_IDLE, 'the session must reset after the retry');
});

t('CMS help hides the publish commands', function () {
    $env = env(['cms_mode' => true, 'cms' => new FakeCms()]);
    send($env, mkText('15550000703', 'HELP'));

    contains(FakeWhatsApp::bodies(), 'Publishing happens only in the CMS', 'help must explain the CMS-only publish rule');
    notContains(FakeWhatsApp::bodies(), 'PUBLISH — publish', 'help must not advertise chat publishing');
});

// ---------------------------------------------------------------- video

echo "— video handling\n";

t('a video is stored as a video, never as a product image', function () {
    $env = env();
    $from = '15550000621';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID1'));

    $data = $env->store->get($from);
    ok(count($data['videos']) === 1, 'one video stored');
    ok($data['images'] === [], 'a video must not enter the image gallery');
    ok(count($data['video_frames']) === 2, 'frames kept for analysis');
    ok(($data['videos'][0]['media_id'] ?? '') === 'VID1', 'the video id is kept');
    contains(FakeWhatsApp::bodies(), 'Got the video', 'singular video notice');
});

t('the acknowledgement is singular/plural correct', function () {
    $env = env();
    $from = '15550000622';
    startEn($env, $from);
    send($env, mkImage($from, 'ACK1'));
    contains(FakeWhatsApp::bodies(), 'Received 1 photo', 'one photo is singular');

    send($env, mkImage($from, 'ACK2'));
    contains(FakeWhatsApp::bodies(), 'Received 2 photos', 'two photos are plural');
    notContains(FakeWhatsApp::bodies(), 'photo(s)', 'never use parenthesised plurals');

    send($env, mkVideo($from, 'ACKV1'));
    contains(FakeWhatsApp::bodies(), 'Received 2 photos and 1 video', 'mixed media is counted separately');
});

t('video frames are what the vision model reads', function () {
    $env = env();
    $from = '15550000623';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID2'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));
    pickCategory($env, $from);

    ok($env->analyzer->lastImageCount === 2, 'frames should reach the AI, got ' . $env->analyzer->lastImageCount);
});

t('a video-only submission analyses but the preview warns it has no photo', function () {
    $env = env();
    $from = '15550000624';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID3'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));
    pickCategory($env, $from);

    $data = $env->store->get($from);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'video-only preview should be reachable');
    contains(FakeWhatsApp::bodies(), 'no photo yet', 'preview must warn about the missing product photo');
    contains(FakeWhatsApp::bodies(), 'Videos', 'preview should list the video');
});

t('a video-only submission cannot be saved without a photo', function () {
    $env = env();
    $from = '15550000625';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID4'));
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkText($from, 'ANALYZE'));
    pickCategory($env, $from);

    $data = $env->store->get($from);
    send($env, mkInteractive($from, act('DRAFT', $data)));
    contains(FakeWhatsApp::bodies(), 'no photo yet', 'the create guard must explain the missing photo');
    ok(FakeProducts::productAttempts() === [], 'no product may be created without a photo');
});

t('a duplicate video is ignored', function () {
    $env = env();
    $from = '15550000626';
    startEn($env, $from);
    $msg = mkVideo($from, 'VID5');
    send($env, $msg);
    send($env, $msg);

    ok(count($env->store->get($from)['videos']) === 1, 'one video stored');
    ok(count(FakeWhatsApp::$downloads) === 1, 'video downloaded once');
});

t('the configured video cap is enforced', function () {
    $env = env(['max_videos' => 1]);
    $from = '15550000627';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID6'));
    send($env, mkVideo($from, 'VID7'));

    contains(FakeWhatsApp::bodies(), 'Maximum 1 video', 'should report the cap');
    ok(count($env->store->get($from)['videos']) === 1, 'only one video stored');
});

t('an unreadable video is skipped without breaking the flow', function () {
    $env = env();
    $from = '15550000628';
    startEn($env, $from);
    $env->video->throwMessage = 'ffmpeg is not installed on this host.';
    send($env, mkVideo($from, 'VID8'));

    contains(FakeWhatsApp::bodies(), 'couldn’t read anything usable', 'should explain the unreadable video');
    $data = $env->store->get($from);
    ok($data['videos'] === [], 'video not stored');
    ok($data['state'] === Conversation::STATE_COLLECTING, 'still collecting');
});

t('an unsupported video mime is rejected', function () {
    $env = env();
    $from = '15550000629';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID9', 'application/pdf'));

    contains(FakeWhatsApp::bodies(), 'corrupt or in a format', 'should reject the mime');
    ok($env->store->get($from)['videos'] === [], 'video not stored');
});

t('an oversized video is rejected with a size hint', function () {
    $env = env(['max_video_bytes' => 10]);
    $from = '15550000630';
    startEn($env, $from);
    send($env, mkVideo($from, 'VID10'));

    contains(FakeWhatsApp::bodies(), 'larger than', 'should mention the size limit');
    ok($env->store->get($from)['videos'] === [], 'video not stored');
});

t('a new video after the preview returns the product to collection', function () {
    $env = env();
    $from = '15550000631';
    $data = reachPreview($env, $from, 'MIX', 1);
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'preview first');

    send($env, mkVideo($from, 'MIXV1'));
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'new video invalidates the preview');
});

t('a photo and a video in one payload get one combined notice', function () {
    $env = env();
    $from = '15550000632';
    startEn($env, $from);
    $before = count(FakeWhatsApp::$sent);

    send($env, batchPayload(mkImage($from, 'CB1'), mkVideo($from, 'CBV1')));

    $new = array_slice(FakeWhatsApp::$sent, $before);
    ok(count($new) === 2, 'one notice and one ack, got ' . count($new));
    ok(str_contains($new[0]['body'], 'Got the photo and video'), 'combined notice, got: ' . $new[0]['body']);
    ok(str_contains($new[1]['body'], 'Received 1 photo and 1 video'), 'combined ack, got: ' . $new[1]['body']);
});

t('two photos and a video in one payload say "photos and video"', function () {
    $env = env();
    $from = '15550000633';
    startEn($env, $from);
    $before = count(FakeWhatsApp::$sent);

    send($env, batchPayload(mkImage($from, 'CB2'), mkImage($from, 'CB3'), mkVideo($from, 'CBV2')));

    $new = array_slice(FakeWhatsApp::$sent, $before);
    ok(count($new) === 2, 'one notice and one ack, got ' . count($new));
    ok(str_contains($new[0]['body'], 'Got the photos and video'), 'plural photos, singular video, got: ' . $new[0]['body']);
    ok(str_contains($new[1]['body'], 'Received 2 photos and 1 video'), 'combined ack, got: ' . $new[1]['body']);
});

t('a video is staged and handed to the store for the product page', function () {
    $env = env();
    $from = '15550000634';
    collect($env, $from, 'PV', 1);
    send($env, mkVideo($from, 'PVV1'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok(count($data['videos'] ?? []) === 1, 'one video stored');
    $file = (string) ($data['videos'][0]['file'] ?? '');
    ok($file !== '' && is_file($file), 'clip bytes staged on disk');
    contains(FakeWhatsApp::bodies(), 'shown in the photo gallery', 'preview should say the clip reaches the gallery');

    send($env, mkInteractive($from, act('PUBLISH', $data)));

    $attempts = FakeProducts::productAttempts();
    ok(count($attempts) === 1, 'one create attempt');
    $handed = $attempts[0]['data']['videos'] ?? [];
    ok(count($handed) === 1, 'create payload carries one clip, got ' . json_encode($handed));
    ok(($handed[0]['mime'] ?? '') === 'video/mp4', 'clip mime preserved');
    ok(($handed[0]['base64'] ?? '') !== '', 'clip bytes reach the store service');
    ok(($attempts[0]['data']['video_mode'] ?? '') === 'gallery', 'payload asks for gallery placement');
    ok(!is_file($file), 'staged clip removed after publishing');
});

t('publishing a saved draft reuses the uploaded clip', function () {
    $env = env();
    $from = '15550000635';
    collect($env, $from, 'DV', 1);
    send($env, mkVideo($from, 'DVV1'));
    finishAnalysis($env, $from);
    $data = $env->store->get($from);

    send($env, mkInteractive($from, act('DRAFT', $data)));
    $draft = $env->store->get($from);
    ok(($draft['video_media'][0]['url'] ?? '') === 'https://store.test/wp-content/uploads/wa-video-1.mp4', 'draft result carries the uploaded clip');

    send($env, mkInteractive($from, 'DRAFT_PUBLISH:' . $draft['epoch'] . ':' . (int) $draft['version']));

    $updates = FakeProducts::updateAttempts();
    ok(count($updates) === 1, 'one update attempt');
    ok(($updates[0]['data']['video_media'][0]['url'] ?? '') === 'https://store.test/wp-content/uploads/wa-video-1.mp4', 'update reuses the draft upload');
    ok(count($updates[0]['data']['videos'] ?? []) === 1, 'raw clip is still available for a fresh upload if needed');
});

t('VIDEO_EMBED=false keeps clips analysis-only', function () {
    $env = env(['video_mode' => 'none']);
    $from = '15550000636';
    collect($env, $from, 'NV', 1);
    send($env, mkVideo($from, 'NVV1'));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok(($data['videos'][0]['file'] ?? '') === '', 'no clip staged when embedding is off');
    contains(FakeWhatsApp::bodies(), 'analysis only', 'preview should stay analysis-only');

    send($env, mkInteractive($from, act('PUBLISH', $data)));
    $attempts = FakeProducts::productAttempts();
    ok(($attempts[0]['data']['videos'] ?? []) === [], 'no clip handed to the store');
});

// ---------------------------------------------------------------- preview

echo "— preview & actions\n";

t('publishing is available by default', function () {
    $env = env();
    $data = reachPreview($env, '15550000709');
    $last = end(FakeWhatsApp::$sent);
    ok(in_array('ACT:PUBLISH:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 'default menu must offer PUBLISH');
});

t('the final menu is exactly Draft / Cancel while publishing is disabled', function () {
    $env = env(['enable_publish' => false]);
    $from = '15550000701';
    $data = reachPreview($env, $from);

    $last = end(FakeWhatsApp::$sent);
    ok($last['type'] === 'buttons', 'actions are sent as buttons, got ' . $last['type']);
    ok(in_array('ACT:DRAFT:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 'draft id must be version-bound');
    ok(in_array('ACT:CANCEL:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 'cancel id must be version-bound');
    ok(count($last['ids']) === 2, 'menu must have exactly two rows, got ' . json_encode($last['ids']));
    ok(!in_array('ACT:PUBLISH:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 'publish hidden while disabled');
    ok(!in_array('ACT:EDIT:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 'EDIT is text-only, not a button');
});

t('the action hint only advertises actions that are available', function () {
    $off = env(['enable_publish' => false]);
    reachPreview($off, '15550003101', 'OFF');
    $offMenu = end(FakeWhatsApp::$sent);
    ok($offMenu['type'] === 'buttons', 'disabled: expected buttons, got ' . $offMenu['type']);
    ok(in_array('ACT:DRAFT:' . ($off->store->get('15550003101')['epoch']??'') . ':' . ($off->store->get('15550003101')['version']??0), $offMenu['ids'], true), 'draft present when disabled');
    ok(!in_array('ACT:PUBLISH:' . ($off->store->get('15550003101')['epoch']??'') . ':' . ($off->store->get('15550003101')['version']??0), $offMenu['ids'], true), 'publish hidden while disabled');
    ok(strpos($offMenu['body'], 'PUBLISH') === false, 'disabled menu must not advertise PUBLISH: ' . $offMenu['body']);

    $on = env(['enable_publish' => true]);
    $onData = reachPreview($on, '15550003102', 'ON');
    $onMenu = end(FakeWhatsApp::$sent);
    ok(in_array('ACT:PUBLISH:' . $onData['epoch'] . ':' . $onData['version'], $onMenu['ids'], true), 'enabled menu should carry the PUBLISH action id');
    ok($onMenu['ids'][0] === act('DRAFT', $onData) && $onMenu['ids'][1] === act('CANCEL', $onData) && $onMenu['ids'][2] === act('PUBLISH', $onData), 'order must be Draft, Cancel, Publish, got ' . json_encode($onMenu['ids']));
});

t('a publish attempt while disabled explains and re-offers the menu', function () {
    $env = env(['enable_publish' => false]);
    $from = '15550003103';
    $data = reachPreview($env, $from, 'P1');
    send($env, mkText($from, 'PUBLISH'));

    contains(FakeWhatsApp::bodies(), 'Publishing is disabled', 'should explain that publishing is off');
    $last = end(FakeWhatsApp::$sent);
    ok($last['type'] === 'buttons', 'should re-offer the action menu as buttons, got ' . $last['type']);
    ok(!in_array('ACT:PUBLISH:' . $data['epoch'] . ':' . $data['version'], $last['ids'], true), 're-offered menu must not include PUBLISH');
    ok(FakeProducts::productAttempts() === [], 'a disabled publish must create nothing');
});

t('a stale (old version) action is rejected without creating anything', function () {
    $env = env();
    $from = '15550000702';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, 'ACT:DRAFT:' . $data['epoch'] . ':' . ($data['version'] + 5)));

    contains(FakeWhatsApp::bodies(), 'older preview', 'should report the stale action');
    ok(FakeProducts::productAttempts() === [], 'no product from a stale action');
});

t('CANCEL resets the submission and creates nothing', function () {
    $env = env();
    $from = '15550000703';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('CANCEL', $data)));

    contains(FakeWhatsApp::bodies(), 'no product was created', 'should confirm the cancel');
    ok($env->conv->get($from)['state'] === Conversation::STATE_IDLE, 'back to idle');
    ok(FakeProducts::productAttempts() === [], 'no product created');
});

t('free text on the preview re-offers the actions instead of acting', function () {
    $env = env();
    $from = '15550000704';
    $data = reachPreview($env, $from);
    send($env, mkText($from, 'please publish now'));

    contains(FakeWhatsApp::bodies(), 'What would you like to do', 'should re-offer the actions');
    ok(FakeProducts::productAttempts() === [], 'free text must never create a product');
});

t('buttons-send failure falls back to a text prompt', function () {
    $env = env();
    $from = '15550000705';
    startEn($env, $from);
    send($env, mkImage($from, 'S1'));
    send($env, mkText($from, 'MRP 1499'));
    FakeWhatsApp::$failButtons = true;
    finishAnalysis($env, $from);

    contains(FakeWhatsApp::bodies(), 'What would you like to do', 'text fallback should appear');
});

t('a neutral product is never labelled with a gender', function () {
    $env = env();
    $from = '15550000706';
    $data = reachPreview($env, $from);

    ok(($data['audience']['value'] ?? '') === Audience::UNKNOWN, 'watch must stay unknown, got ' . json_encode($data['audience']));
    contains(FakeWhatsApp::bodies(), 'Unknown / Needs review', 'preview should show the unknown audience');
    notContains(FakeWhatsApp::bodies(), 'Women  (confirmed)', 'must not force a gendered label');
});

t('audience is inferred from explicit language and can be corrected', function () {
    $env = env();
    $from = '15550000707';
    $env->analyzer->payload['audience'] = 'women';
    $env->analyzer->payload['audience_confidence'] = 0.85;
    $data = reachPreview($env, $from);
    ok(($data['audience']['source'] ?? '') === 'inferred', 'AI audience should be marked inferred');
    contains(FakeWhatsApp::bodies(), 'Audience was inferred', 'should tell the operator it was inferred');

    send($env, mkText($from, 'AUDIENCE: Men'));
    $after = $env->store->get($from);
    ok(($after['audience']['value'] ?? '') === Audience::MEN, 'operator correction should win');
    ok(($after['audience']['source'] ?? '') === 'user', 'correction should be marked user-confirmed');
    contains(FakeWhatsApp::bodies(), 'Men  (confirmed)', 'preview should show a confirmed audience');
});

// ---------------------------------------------------------------- pricing

echo "— pricing & currency\n";

t('MRP is parsed into a numeric regular price and sale price is kept separate', function () {
    $env = env();
    $from = '15550003201';
    $data = reachPreview($env, $from, 'PRC', 1, 'MRP ₹1,49,999.50', 'Sale price ₹1,19,999');

    ok(($data['fields']['mrp'] ?? '') === '149999.50', 'commas and symbol stripped, got ' . ($data['fields']['mrp'] ?? 'null'));
    ok(($data['fields']['sale_price'] ?? '') === '119999', 'sale price normalized, got ' . ($data['fields']['sale_price'] ?? 'null'));
    contains(FakeWhatsApp::bodies(), '₹1,49,999.50', 'preview should display the normalized MRP');

    send($env, mkInteractive($from, act('DRAFT', $data)));
    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(($attempt['data']['mrp'] ?? '') === '149999.50', 'payload carries MRP');
    ok(($attempt['data']['sale_price'] ?? '') === '119999', 'payload carries sale price separately');
});

t('a sale price at or above MRP is dropped and flagged', function () {
    $env = env();
    $from = '15550003202';
    $data = reachPreview($env, $from, 'SALE', 1, 'MRP 1499', 'Sale price 1499');

    ok(($data['fields']['sale_price'] ?? '') === '', 'invalid sale price must be dropped');
    contains(FakeWhatsApp::bodies(), 'Sale price must be lower than MRP', 'preview should flag the dropped sale');
});

t('a currency mismatch with the store is flagged but never silently converted', function () {
    $env = env();
    $from = '15550003203';
    $data = reachPreview($env, $from, 'CUR', 1, '$ 99');

    ok(($data['fields']['mrp'] ?? '') === '99', 'amount preserved');
    ok(($data['currency'] ?? '') === 'USD', 'detected currency preserved');
    contains(FakeWhatsApp::bodies(), 'Currency mismatch', 'preview should flag the mismatch');

    send($env, mkInteractive($from, act('DRAFT', $data)));
    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(($attempt['data']['mrp'] ?? '') === '99', 'payload keeps the numeric amount');
});

t('currency mismatch can be explicitly allowed', function () {
    $env = env(['allow_currency_mismatch' => true]);
    $from = '15550003204';
    reachPreview($env, $from, 'CUR2', 1, '$ 99');

    notContains(FakeWhatsApp::bodies(), 'Currency mismatch', 'no warning when the operator allowed it');
});

t('ProductService guarantees a public URL when WooCommerce omits permalink', function () {
    $ref = new ReflectionMethod(ProductService::class, 'permalinkFor');
    $ref->setAccessible(true);

    $withFetch = new class ('https://store.test', 'ck', 'cs', 'u', 'p') extends ProductService {
        public function getProduct(int $id): ?array
        {
            return ['id' => $id, 'permalink' => 'https://store.test/product/fetched'];
        }
    };
    $fetched = $ref->invoke($withFetch, ['id' => 12, 'permalink' => ''], 'publish');
    ok($fetched === 'https://store.test/product/fetched', 'should re-read the product permalink, got ' . var_export($fetched, true));

    $withoutFetch = new class ('https://store.test', 'ck', 'cs', 'u', 'p') extends ProductService {
        public function getProduct(int $id): ?array
        {
            return null;
        }
    };
    $fallback = $ref->invoke($withoutFetch, ['id' => 12, 'permalink' => ''], 'publish');
    ok($fallback === 'https://store.test/?p=12', 'should fall back to ?p=id, got ' . var_export($fallback, true));
});

t('the real ProductService maps MRP to regular_price and strips formatting', function () {
    $svc = new ProductService('https://store.test', 'ck', 'cs', 'u', 'p');
    $method = new ReflectionMethod(ProductService::class, 'buildPayload');

    $payload = $method->invoke($svc, [
        'title' => 'Test',
        'mrp' => '₹1,499',
        'sale_price' => 'INR 1,199',
    ], 'draft');
    ok($payload['regular_price'] === '1499', 'regular_price should be 1499, got ' . var_export($payload['regular_price'] ?? null, true));
    ok($payload['sale_price'] === '1199', 'sale_price should be 1199, got ' . var_export($payload['sale_price'] ?? null, true));

    $invalid = $method->invoke($svc, ['title' => 'Test', 'mrp' => '1499', 'sale_price' => '1499'], 'draft');
    ok(!isset($invalid['sale_price']), 'a sale price not below MRP must not reach WooCommerce');
});

t('a media upload that fails after landing is reused instead of duplicated', function () {
    $svc = new ProductService('https://store.test', 'ck', 'cs', 'u', 'p');

    $mock = new \GuzzleHttp\Handler\MockHandler([
        new \GuzzleHttp\Psr7\Response(500, [], '{"code":"server_error"}'),
        new \GuzzleHttp\Psr7\Response(500, [], '{"code":"server_error","message":"boom"}'),
        new \GuzzleHttp\Psr7\Response(200, [], json_encode([
            ['id' => 42, 'source_url' => 'https://store.test/wp-content/uploads/2026/11/WA1.jpg'],
        ])),
    ]);
    $http = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($mock)]);
    $prop = new ReflectionProperty(ProductService::class, 'http');
    $prop->setAccessible(true);
    $prop->setValue($svc, $http);

    $method = new ReflectionMethod(ProductService::class, 'uploadMedia');
    $method->setAccessible(true);
    $result = $method->invoke($svc, 'WA1.jpg', 'image/jpeg', base64_encode('fake-image-bytes'));

    ok(($result['id'] ?? 0) === 42, 'the already-uploaded attachment must be reused, got ' . json_encode($result));
    ok(count($mock) === 0, 'the recovery lookup must stop the retry loop');
});

t('the real ProductService embeds uploaded clips above the description', function () {
    $svc = new ProductService('https://store.test', 'ck', 'cs', 'u', 'p');
    $method = new ReflectionMethod(ProductService::class, 'applyVideoEmbeds');

    $payload = $method->invoke($svc, ['description' => 'Nice watch.'], [
        ['id' => 5, 'url' => 'https://store.test/wp-content/uploads/2026/11/clip.mp4'],
    ]);
    ok(str_contains((string) $payload['description'], '<video'), 'the description should carry a video element');
    ok(str_contains((string) $payload['description'], 'src="https://store.test/wp-content/uploads/2026/11/clip.mp4"'), 'the video src must be the uploaded url');
    ok(strpos($payload['description'], '<video') < strpos($payload['description'], 'Nice watch.'), 'the player sits above the copy');

    $untouched = $method->invoke($svc, ['description' => 'No clips.'], []);
    ok($untouched['description'] === 'No clips.', 'no clip must mean no change');

    $urlless = $method->invoke($svc, ['description' => 'x'], [['id' => 9, 'url' => '']]);
    ok($urlless['description'] === 'x', 'a media entry without a url is skipped');
});

t('the real ProductService writes the WooCommerce 11 video gallery meta', function () {
    $svc = new ProductService('https://store.test', 'ck', 'cs', 'u', 'p');
    $method = new ReflectionMethod(ProductService::class, 'videoGalleryMeta');

    $meta = $method->invoke($svc, [
        ['id' => 5, 'url' => 'https://store.test/wp-content/uploads/2026/11/clip.mp4'],
        ['id' => 0, 'url' => 'https://store.test/skipped.mp4'],
        ['id' => 7, 'url' => 'https://store.test/wp-content/uploads/2026/11/clip-2.mp4'],
    ]);
    ok(is_array($meta), 'media with ids must produce gallery meta');
    ok(($meta['key'] ?? '') === '_wc_video_gallery', 'meta key must match the WooCommerce core key');
    $items = json_decode((string) $meta['value'], true);
    ok(is_array($items) && count($items) === 2, 'entries without an id are skipped, got ' . json_encode($items));
    ok(($items[0]['id'] ?? 0) === 5 && ($items[1]['id'] ?? 0) === 7, 'attachment ids preserved in order');
    ok(($items[0]['position'] ?? -1) < ($items[1]['position'] ?? -1), 'later clips sort after earlier ones');
    ok(($items[0]['position'] ?? 0) >= 1000, 'positions clamp to the gallery end (after the photos)');

    ok($method->invoke($svc, []) === null, 'no clips must mean no meta entry');
    ok($method->invoke($svc, [['id' => 0, 'url' => 'x']]) === null, 'id-less entries produce no meta');

    $mode = new ReflectionMethod(ProductService::class, 'videoMode');
    ok($mode->invoke($svc, ['video_mode' => 'gallery']) === 'gallery', 'gallery is the default mode');
    ok($mode->invoke($svc, ['video_mode' => 'description']) === 'description', 'description mode is honoured');
    ok($mode->invoke($svc, ['video_mode' => 'none']) === 'none', 'none disables placement');
    ok($mode->invoke($svc, ['video_mode' => 'weird']) === 'gallery', 'unknown values fall back to the gallery');
});

t('VIDEO_EMBED=description keeps the clip above the copy instead of the gallery', function () {
    $env = env(['video_mode' => 'description']);
    $from = '15550000637';
    collect($env, $from, 'DV2', 1);
    send($env, mkVideo($from, 'DVV2'));
    finishAnalysis($env, $from);

    contains(FakeWhatsApp::bodies(), 'shown on the product page', 'preview should mention the product page');

    $data = $env->store->get($from);
    send($env, mkInteractive($from, act('PUBLISH', $data)));

    $attempts = FakeProducts::productAttempts();
    ok(($attempts[0]['data']['video_mode'] ?? '') === 'description', 'payload asks for description placement');
});

t('PriceNormalizer handles common Indian price formats', function () {
    $a = PriceNormalizer::parse('₹1,49,999.50');
    ok(($a['amount'] ?? '') === '149999.50' && ($a['currency'] ?? '') === 'INR', 'lakh separators: ' . json_encode($a));

    $b = PriceNormalizer::parse('Rs. 1499/-');
    ok(($b['amount'] ?? '') === '1499' && ($b['currency'] ?? '') === 'INR', 'Rs format: ' . json_encode($b));

    $c = PriceNormalizer::parse('INR 1499');
    ok(($c['amount'] ?? '') === '1499' && ($c['currency'] ?? '') === 'INR', 'INR prefix: ' . json_encode($c));

    ok(PriceNormalizer::parse('free of cost') === null, 'text is not a price');
    ok(PriceNormalizer::parse('1499', false) === null, 'bare numbers need explicit permission');
    ok(PriceNormalizer::format('0') === null, 'zero is not a price');
    ok(PriceNormalizer::format('-5') === null, 'negative is not a price');
    ok(PriceNormalizer::format('1.999') === null, 'more than two decimals is rejected');
});

t('a currency marker binds its own amount, not the first number in the text', function () {
    $blob = "Transform your space with 16 million customizable colours.\n\nMRP: ₹4,499\n\nBrand: NUVORA";
    $r = PriceNormalizer::parse($blob);
    ok(($r['amount'] ?? '') === '4499', 'the rupee amount must win over "16 million", got ' . json_encode($r));

    ok(PriceNormalizer::parse('16 million colours') === null, 'prose numbers are not prices');
    ok(PriceNormalizer::parse('- 16 million RGB colour options') === null, 'a bullet is not a price');
    ok(PriceNormalizer::parse('16 million colours, ₹4,499')['amount'] === '4499', 'marker still binds in mixed prose');

    $before = PriceNormalizer::parse('1499 rupees');
    ok(($before['amount'] ?? '') === '1499', 'amount before the marker word: ' . json_encode($before));
});

t('a pasted multi-line product block is parsed line by line', function () {
    $env = env();
    $from = '15550000601';
    startEn($env, $from);
    send($env, mkImage($from, 'L1'));
    send($env, mkText($from, implode("\n", [
        'Product Name: LumiNest – Smart Ambient Table Lamp',
        'Description: Transform your living space with the LumiNest Smart Ambient Lamp.',
        'Featuring 16 million customizable colours and touch-sensitive controls.',
        '',
        'MRP: ₹4,499',
        '',
        'Category: Home & Living → Lighting → Smart Lamps',
        'Colour: Pearl White',
        'Key Features:',
        '- 16 million RGB colour options',
        '- USB-C powered',
    ])));
    finishAnalysis($env, $from);

    $data = $env->store->get($from);
    ok(($data['fields']['mrp'] ?? '') === '4499', 'MRP must be 4499, got ' . json_encode($data['fields']['mrp'] ?? null));
    ok(($data['fields']['title'] ?? '') === 'LumiNest – Smart Ambient Table Lamp', 'title from "Product Name:", got ' . json_encode($data['fields']['title'] ?? null));
    ok(str_contains((string) ($data['fields']['description'] ?? ''), 'touch-sensitive'), 'wrapped description lines are joined, got ' . json_encode($data['fields']['description'] ?? null));
    ok(($data['fields']['category'] ?? '') === 'Home & Living > Lighting > Smart Lamps', 'arrow separators normalise to ">", got ' . json_encode($data['fields']['category'] ?? null));
});

t('PriceNormalizer flags an invalid sale pair and formats display', function () {
    $pair = PriceNormalizer::pair('999', '1099');
    ok(in_array('sale_not_below_mrp', $pair['issues'], true), 'sale above MRP should be flagged');
    ok($pair['sale'] === '', 'invalid sale cleared');

    ok(PriceNormalizer::display('1499', 'INR') === '₹1,499', 'display formatting');
    ok(PriceNormalizer::display('1499.5', 'INR') === '₹1,499.50', 'decimal display');
});

// ---------------------------------------------------------------- editing

echo "— edit flow\n";

t('EDIT enters editing, labeled edits are applied, DONE re-previews', function () {
    $env = env();
    $from = '15550000801';
    $data = reachPreview($env, $from);
    send($env, mkText($from, 'EDIT'));

    contains(FakeWhatsApp::bodies(), 'Type DONE when finished', 'should show the editing prompt');
    ok($env->store->get($from)['state'] === Conversation::STATE_EDITING, 'state is editing');

    send($env, mkText($from, 'MRP 999'));
    contains(FakeWhatsApp::bodies(), 'updating', 'should acknowledge the edit');
    ok($env->store->get($from)['state'] === Conversation::STATE_EDITING, 'stays editing until DONE');

    send($env, mkText($from, 'DONE'));
    $data2 = $env->store->get($from);
    ok($data2['state'] === Conversation::STATE_PREVIEW_READY, 'back to preview, got ' . $data2['state']);
    ok($data2['fields']['mrp'] === '999', 'edited price applied, got ' . ($data2['fields']['mrp'] ?? 'null'));
    ok($data2['version'] > $data['version'], 'version must bump so old buttons go stale');
});

t('FEATURE reorders the gallery before creation', function () {
    $env = env();
    $from = '15550000802';
    $data = reachPreview($env, $from, 'PHOTO', 2);

    send($env, mkText($from, 'EDIT'));
    send($env, mkText($from, 'FEATURE 2'));
    contains(FakeWhatsApp::bodies(), 'Main photo is now #2', 'should confirm the reorder');
    send($env, mkText($from, 'DONE'));

    $data2 = $env->store->get($from);
    send($env, mkInteractive($from, act('DRAFT', $data2)));

    $attempt = FakeProducts::productAttempts()[0] ?? [];
    ok(str_starts_with((string) ($attempt['first_image'] ?? ''), 'PHOTO2'), 'PHOTO2 should now be first, got ' . ($attempt['first_image'] ?? 'null'));
});

// ---------------------------------------------------------------- creation

echo "— product creation\n";

t('SAVE AS DRAFT creates one draft and keeps it resumable', function () {
    $env = env();
    $from = '15550000901';
    collect($env, $from);
    finishAnalysis($env, $from);
    $data = $env->store->get($from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $attempts = FakeProducts::productAttempts();
    ok(count($attempts) === 1, 'exactly one create, got ' . count($attempts));
    $attempt = $attempts[0];
    ok($attempt['status'] === 'draft', 'status draft');
    ok($attempt['data']['title'] === 'Silver Chronograph Watch', 'title carried');
    ok($attempt['data']['mrp'] === '1499', 'MRP carried, got ' . var_export($attempt['data']['mrp'], true));
    ok($attempt['data']['category_id'] === 5, 'category id carried');
    ok($attempt['images'] === 1, 'image passed through');

    contains(FakeWhatsApp::bodies(), 'Draft saved', 'should confirm the draft');
    contains(FakeWhatsApp::bodies(), 'action=edit', 'should include the WooCommerce edit link');
    $state = $env->conv->get($from);
    ok($state['state'] === Conversation::STATE_DRAFT_SAVED, 'draft stays resumable, got ' . $state['state']);
    ok(($state['draft_product']['id'] ?? 0) > 0, 'draft product is remembered');
});

t('a duplicate draft confirmation cannot create or update a second time', function () {
    $env = env();
    $from = '15550000902';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));
    send($env, mkInteractive($from, act('DRAFT', $data)));

    ok(count(FakeProducts::productAttempts()) === 1, 'only one create allowed');
    ok(FakeProducts::updateAttempts() === [], 'a repeated tap must not write to the store again');
  contains(FakeWhatsApp::bodies(), 'Draft saved', 'the result should be re-sent');
});

t('publishing a saved draft updates the same product', function () {
    $env = env(['enable_publish' => true, 'publish_confirm' => true]);
    $from = '15550000903';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));
    $draftId = (int) ($env->conv->get($from)['draft_product']['id'] ?? 0);

    send($env, mkText($from, 'PUBLISH'));
    contains(FakeWhatsApp::bodies(), 'VISIBLE to customers immediately', 'should ask for publish confirmation');
    send($env, mkInteractive($from, pubConfirm($env->conv->get($from))));

    ok(count(FakeProducts::productAttempts()) === 1, 'no second product should be created');
    $updates = FakeProducts::updateAttempts();
    ok(count($updates) === 1, 'exactly one update, got ' . count($updates));
    ok((int) $updates[0]['id'] === $draftId, 'update should target the saved draft');
    ok($updates[0]['status'] === 'publish', 'update status should be publish');
    contains(FakeWhatsApp::bodies(), 'Product published', 'should confirm the publish');
    ok($env->conv->get($from)['state'] === Conversation::STATE_IDLE, 'session completes after publishing');
});

t('ENABLE_PUBLISH=false rejects any publish attempt', function () {
    $env = env(['enable_publish' => false]);
    $from = '15550000904';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('PUBLISH', $data)));

    contains(FakeWhatsApp::bodies(), 'Publishing is disabled', 'should refuse publishing');
    ok(FakeProducts::productAttempts() === [], 'no product created');
});

t('publishing requires an explicit version-bound confirmation when enabled', function () {
    $env = env(['enable_publish' => true, 'publish_confirm' => true]);
    $from = '15550000905';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('PUBLISH', $data)));

    contains(FakeWhatsApp::bodies(), 'VISIBLE to customers immediately', 'should demand confirmation');
    ok(FakeProducts::productAttempts() === [], 'nothing created before confirmation');

    send($env, mkInteractive($from, 'PUB_CONFIRM:' . $data['epoch'] . ':' . ($data['version'] + 3)));
    ok(FakeProducts::productAttempts() === [], 'stale confirmation must be refused');

    send($env, mkInteractive($from, pubConfirm($data)));
    $attempts = FakeProducts::productAttempts();
    ok(count($attempts) === 1 && $attempts[0]['status'] === 'publish', 'published exactly once');
    contains(FakeWhatsApp::bodies(), 'Product published', 'should confirm the publish');
});

t('PUBLISH_CONFIRM=false publishes immediately after the version-bound action', function () {
    $env = env(['enable_publish' => true, 'publish_confirm' => false]);
    $from = '15550000906';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('PUBLISH', $data)));

    $attempts = FakeProducts::productAttempts();
    ok(count($attempts) === 1 && $attempts[0]['status'] === 'publish', 'single publish');
    ok($env->conv->get($from)['state'] === Conversation::STATE_IDLE, 'session completes');
    contains(FakeWhatsApp::bodies(), 'View as a customer', 'publish result should invite a customer-view check');
    contains(FakeWhatsApp::bodies(), 'https://store.test/?p=', 'publish result should carry the public URL, not the admin edit link');
});

t('all image uploads failing aborts creation and keeps the preview', function () {
    $env = env();
    $from = '15550000907';
    $data = reachPreview($env, $from);
    FakeProducts::$failMode = 'all_upload';
    send($env, mkInteractive($from, act('DRAFT', $data)));

    contains(FakeWhatsApp::bodies(), 'All image uploads failed', 'should report the upload failure');
    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'preview preserved for a retry');
    ok(FakeProducts::$store === [], 'no product stored');

    FakeProducts::$failMode = null;
    send($env, mkText($from, 'RETRY'));
    contains(FakeWhatsApp::bodies(), 'Draft saved', 'retry should succeed');
    ok(count(FakeProducts::productAttempts()) === 2, 'first attempt failed, second succeeded');
});

t('a definitive failure reports the reason and allows RETRY', function () {
    $env = env();
    $from = '15550000908';
    $data = reachPreview($env, $from);
    FakeProducts::$failMode = 'certain';
    send($env, mkInteractive($from, act('DRAFT', $data)));

    contains(FakeWhatsApp::bodies(), 'Product creation failed', 'should report the failure');
    contains(FakeWhatsApp::bodies(), 'internal server error', 'should surface the store reason');
    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'preview preserved');
});

t('partial upload failure still creates the product with a warning', function () {
    $env = env();
    $from = '15550000909';
    $data = reachPreview($env, $from, 'IMG', 3);
    FakeProducts::$failMode = 'partial';
    send($env, mkInteractive($from, act('DRAFT', $data)));

    contains(FakeWhatsApp::bodies(), 'Draft saved', 'product still created');
    contains(FakeWhatsApp::bodies(), 'failed to upload', 'should warn about the failed image');
    ok(count(FakeProducts::productAttempts()) === 1, 'one create');
});

t('an uncertain create reports uncertainty and reconciles on RETRY', function () {
    $env = env();
    $from = '15550000910';
    $data = reachPreview($env, $from);
    FakeProducts::$failMode = 'uncertain';
    send($env, mkInteractive($from, act('DRAFT', $data)));

    contains(FakeWhatsApp::bodies(), 'confirm the result', 'should report the uncertain outcome');
    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'still preview_ready');

    FakeProducts::$failMode = null;
    send($env, mkText($from, 'RETRY'));
    contains(FakeWhatsApp::bodies(), 'Draft saved', 'retry should reconcile and confirm');
    ok(count(FakeProducts::productAttempts()) === 1, 'only one real create attempt');
    ok(count(array_filter(FakeProducts::$attempts, static fn ($a) => $a['kind'] === 'reconcile')) === 1, 'reconciled once');
    ok($env->conv->get($from)['state'] === Conversation::STATE_DRAFT_SAVED, 'draft is saved after reconciliation');
});

t('a WhatsApp send failure after creation is recovered by RETRY without duplicating', function () {
    $env = env();
    $from = '15550000911';
    $data = reachPreview($env, $from);
    FakeWhatsApp::$failBodyContains = 'Draft saved';
    send($env, mkInteractive($from, act('DRAFT', $data)));

    ok(count(FakeProducts::productAttempts()) === 1, 'product created once');
    contains(FakeWhatsApp::bodies(), 'Something went wrong', 'user should be told something failed');

    FakeWhatsApp::$failBodyContains = null;
    send($env, mkText($from, 'RETRY'));
    contains(FakeWhatsApp::bodies(), 'Draft saved', 'result should be re-sent');
    ok(count(FakeProducts::productAttempts()) === 1, 'no duplicate product');
    ok(FakeProducts::updateAttempts() === [], 'no duplicate update either');
});

t('cancelling after a saved draft never deletes the WooCommerce product', function () {
    $env = env();
    $from = '15550000912';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));
    $draftId = (int) ($env->conv->get($from)['draft_product']['id'] ?? 0);

    send($env, mkText($from, 'CANCEL'));
    contains(FakeWhatsApp::bodies(), 'draft #' . $draftId, 'should name the surviving draft');
    ok($env->conv->get($from)['state'] === Conversation::STATE_IDLE, 'session reset');
    ok(count(FakeProducts::productAttempts()) === 1, 'no second product');
    ok(FakeProducts::updateAttempts() === [], 'cancel must not touch the store');
});

// ---------------------------------------------------------------- auto analysis

echo "— automatic analysis\n";

t('manual mode waits for Submit & Analyze', function () {
    $env = env();
    $from = '15550004000';
    collect($env, $from, 'MANUAL', 1);

    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting without a submit');
    ok($env->analyzer->calls === 0, 'no AI call before the submit button');
    ok($env->handler->tick(false) === 0, 'cron must not analyse when auto mode is off');

    send($env, mkInteractive($from, 'ANALYZE'));
    pickCategory($env, $from);
    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'Submit & Analyze reaches preview');
    ok($env->analyzer->calls === 1, 'one AI call after submit');
});

t('tick(true) analyses a collecting conversation without any manual command', function () {
    $env = env();
    $from = '15550004001';
    collect($env, $from, 'TICK', 1);
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting before the tick');

    $processed = $env->handler->tick(true);
    ok($processed === 1, 'tick should analyse exactly one conversation, got ' . $processed);
    pickCategory($env, $from);
    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'reached preview without ANALYZE');
    contains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'preview should be sent');
    notContains(FakeWhatsApp::bodies(), 'ANALYZE PRODUCT', 'no manual ANALYZE button');
});

t('tick(false) waits for the configured quiet period', function () {
    $env = env(['auto_analyze_enabled' => true, 'auto_analyze_seconds' => 60]);
    $from = '15550004002';
    collect($env, $from, 'WAIT', 1);

    ok($env->handler->tick(false) === 0, 'nothing is due yet');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting');
    ok($env->handler->tick(true) === 1, 'forcing the tick analyses it');
});

t('the post-response drain analyses after the quiet period with no cron', function () {
    $env = env(['auto_analyze_enabled' => true, 'auto_analyze_inline' => true, 'auto_analyze_seconds' => 0]);
    $from = '15550004003';
    startEn($env, $from);
    send($env, mkText($from, 'MRP 1499'));
    send($env, mkImage($from, 'AUTO1'));
    pickCategory($env, $from);

    ok($env->store->get($from)['state'] === Conversation::STATE_PREVIEW_READY, 'inline drain reached preview');
    ok($env->analyzer->calls === 1, 'analysed once');
});

t('tick never analyses conversations without images', function () {
    $env = env();
    $from = '15550004004';
    startEn($env, $from);
    send($env, mkText($from, 'MRP 1499'));

    ok($env->handler->tick(true) === 0, 'no images means no analysis');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting');
});

t('the tick endpoint is closed unless a token is configured and matches', function () {
    ok(!TickAuth::authorize('anything', ''), 'unset token must deny');
    ok(!TickAuth::authorize('', 'secret-token'), 'missing token must deny');
    ok(!TickAuth::authorize('wrong', 'secret-token'), 'wrong token must deny');
    ok(TickAuth::authorize('secret-token', 'secret-token'), 'matching token must allow');
});

// ---------------------------------------------------------------- catalog units

echo "— store taxonomy\n";

t('flat categories become a hierarchy with full-path labels', function () {
    $tax = Taxonomy::fromFlat([
        ['id' => 1, 'name' => 'Mens', 'parent' => 0],
        ['id' => 2, 'name' => 'Footwear', 'parent' => 1],
        ['id' => 3, 'name' => 'Shoes', 'parent' => 2],
    ]);

    ok($tax->count() === 3, 'three nodes');
    ok($tax->label(3) === 'Mens > Footwear > Shoes', 'path label, got ' . $tax->label(3));
    ok($tax->pathNames(3) === ['Mens', 'Footwear', 'Shoes'], 'path names');
    ok(count($tax->children(1)) === 1, 'one child under Mens');
    ok($tax->find(999) === null, 'missing ids are not invented');
});

t('an orphan category is warned about and kept as a root', function () {
    $tax = Taxonomy::fromFlat([
        ['id' => 7, 'name' => 'Shoes', 'parent' => 999],
    ]);
    ok($tax->warnings() !== [], 'should warn about the missing parent');
    ok($tax->label(7) === 'Shoes', 'orphan becomes its own root');
});

t('duplicate leaf names resolve by path, not by name alone', function () {
    $tax = Taxonomy::fromFlat([
        ['id' => 1, 'name' => 'Mens', 'parent' => 0],
        ['id' => 2, 'name' => 'Wallets', 'parent' => 1],
        ['id' => 3, 'name' => 'Womens', 'parent' => 0],
        ['id' => 4, 'name' => 'Wallets', 'parent' => 3],
    ]);

    ok(($tax->resolvePath('Mens > Wallets')['id'] ?? null) === 2, 'men path');
    ok(($tax->resolvePath('Women > Wallets')['id'] ?? null) === 4, 'women path with singular alias');
    ok(($tax->search('Wallets', null, 1)[0]['id'] ?? null) !== null, 'bare name still returns a candidate');
});

t('"men" never matches "women" by substring', function () {
    $tax = Taxonomy::fromFlat([
        ['id' => 1, 'name' => 'Mens', 'parent' => 0],
        ['id' => 2, 'name' => 'Bags', 'parent' => 1],
        ['id' => 3, 'name' => 'Womens', 'parent' => 0],
        ['id' => 4, 'name' => 'Bags', 'parent' => 3],
    ]);
    $ids = array_column($tax->search('men', null, 10), 'id');

    ok(in_array(1, $ids, true), 'Mens should match');
    ok(!in_array(3, $ids, true) && !in_array(4, $ids, true), 'Womens branch must not match "men", got ' . json_encode($ids));
});

t('category normalization folds case, punctuation, plurals and spelling variants', function () {
    ok(Taxonomy::normalize("Men’s T-Shirts") === Taxonomy::normalize('mens tshirts'), 'apostrophe/plural folding');
    ok(Taxonomy::normalize('Jewellery') === Taxonomy::normalize('jewelry'), 'spelling variant');
    ok(Taxonomy::normalize('Ear Buds') === Taxonomy::normalize('earbuds'), 'compound variant');
    ok(Taxonomy::normalize('Art & Posters') === Taxonomy::normalize('art and posters'), 'ampersand');
});

t('a high threshold refuses a weak fuzzy match', function () {
    $tax = Taxonomy::fromFlat([
        ['id' => 1, 'name' => 'Watches', 'parent' => 0],
    ]);
    ok($tax->best('Watches', null, 0.72) !== null, 'exact match passes');
    ok($tax->best('Washing machine', null, 0.72) === null, 'unrelated text does not');
});

// ---------------------------------------------------------------- audience units

echo "— audience model\n";

t('audience aliases normalize into the five supported values', function () {
    ok(Audience::normalize('Male') === Audience::MEN, 'male');
    ok(Audience::normalize('ladies') === Audience::WOMEN, 'ladies');
    ok(Audience::normalize('unisex') === Audience::UNISEX, 'unisex');
    ok(Audience::normalize('N/A') === Audience::OTHER, 'N/A');
    ok(Audience::normalize('something odd') === Audience::UNKNOWN, 'unknown fallback');
    ok(Audience::label(Audience::OTHER) === 'Other / Not applicable', 'label');
});

t('a watch is not automatically gendered but explicit words are honoured', function () {
    $neutral = Audience::infer(['title' => 'Silver Chronograph Watch', 'description' => 'A steel watch.'], [], '');
    ok($neutral['value'] === Audience::UNKNOWN, 'neutral products stay unknown, got ' . json_encode($neutral));

    $mens = Audience::infer(['title' => 'Formal Shoes for Men'], [], '');
    ok($mens['value'] === Audience::MEN && $mens['source'] === 'inferred', 'explicit "for Men"');
});

// ---------------------------------------------------------------- descriptions

echo "— description hygiene\n";

t('AI meta, emojis and markup are removed without dropping real copy', function () {
    $clean = DescriptionSanitizer::sanitize(
        "As an AI, I cannot see the product. Here's a product description: "
        . "A navy cotton shirt with a button-down collar and a straight hem. 🔥"
    );

    ok(!str_contains($clean['text'], 'As an AI'), 'AI meta removed: ' . $clean['text']);
    ok(!str_contains($clean['text'], 'Here\'s a product description'), 'meta opener removed');
    ok(str_contains($clean['text'], 'A navy cotton shirt with a button-down collar and a straight hem.'), 'real copy preserved: ' . $clean['text']);
    ok(!str_contains($clean['text'], '🔥'), 'emoji removed');
    ok(in_array('removed_ai_meta', $clean['issues'], true), 'issue reported');
    ok(in_array('removed_emoji', $clean['issues'], true), 'emoji issue reported');
});

t('natural copy is left untouched', function () {
    $text = 'A silver stainless steel chronograph watch with a black dial and a brown leather strap.';
    $clean = DescriptionSanitizer::sanitize($text);
    ok($clean['text'] === $text, 'text should be unchanged');
    ok($clean['issues'] === [], 'no issues, got ' . json_encode($clean['issues']));
});

t('description paragraphs survive sanitising and are not over-trimmed', function () {
    $text = "A structured navy laptop backpack with a padded back panel.\n\n"
        . "Two zipped compartments and a top grab handle make it practical for daily commutes.";
    $clean = DescriptionSanitizer::sanitize($text);
    ok($clean['text'] === $text, 'a two-paragraph description must survive intact, got ' . json_encode($clean['text']));
    ok($clean['issues'] === [], 'no issues, got ' . json_encode($clean['issues']));

    $spaced = "First paragraph.\n\n\n\nSecond paragraph.";
    ok(DescriptionSanitizer::sanitize($spaced)['text'] === "First paragraph.\n\nSecond paragraph.", 'extra blank lines collapse to one');
});

t('a pasted product-copy block becomes the description verbatim', function () {
    $env = env();
    $from = '15550006001';
    $block = "# ROLEX DAYTONA RAINBOW DIAMOND DIAL – HEAVY QUALITY\n\n"
        . "Experience a bold and luxurious look with the Rolex Daytona Rainbow Diamond Dial Watch. Designed with an eye-catching rainbow-inspired diamond dial, this stunning timepiece brings a premium touch to your wrist.\n\n"
        . "✨ *Premium Heavy Quality:* Carefully crafted with an impressive finish and attention to detail.\n\n"
        . "💎 *Rainbow Diamond Dial:* A striking, colourful diamond-style dial that adds a distinctive luxury appeal.\n\n"
        . "Price: ₹1,900/-";
    startEn($env, $from);
    send($env, mkText($from, $block));
    send($env, mkImage($from, 'P1'));

    $data = $env->store->get($from);
    ok(($data['fields']['title'] ?? '') === 'ROLEX DAYTONA RAINBOW DIAMOND DIAL – HEAVY QUALITY', 'the headline must become the title, got ' . json_encode($data['fields']['title'] ?? null));
    $desc = (string) ($data['fields']['description'] ?? '');
    ok(str_contains($desc, 'Experience a bold'), 'the opening paragraph must be kept, got ' . json_encode($desc));
    ok(str_contains($desc, 'Premium Heavy Quality'), 'the bullets must be kept');
    ok(str_contains($desc, 'Rainbow Diamond Dial'), 'every block must be kept');
    ok(($data['fields']['mrp'] ?? '') === '1900', 'the price line must still be parsed, got ' . ($data['fields']['mrp'] ?? '-'));
    ok(!str_contains($desc, 'Price:'), 'the price line must not remain in the copy');

    send($env, mkText($from, 'ANALYZE'));
    $data = $env->store->get($from);
    $kept = (string) ($data['analysis']['description'] ?? '');
    ok(str_contains($kept, 'Premium Heavy Quality'), 'analysis must not shrink user copy, got ' . json_encode($kept));
    ok(str_contains($kept, 'Premium Heavy Quality: Carefully crafted'), 'markup must be stripped from the kept copy, got ' . json_encode($kept));
    ok(!str_contains($kept, '✨'), 'emojis must be stripped from the kept copy');
});

t('a two-paragraph paste keeps its paragraph break', function () {
    $env = env();
    $from = '15550006003';
    $block = "Jaeger-LeCoultre Master Ultra Thin Moon automatic watch with a silver-tone dial, moon phase display and an exhibition case back."
        . "\n\nSupplied with the original box, warranty card and a premium black leather strap, ready for daily wear or gifting.";
    startEn($env, $from);
    send($env, mkText($from, $block));

    $data = $env->store->get($from);
    $desc = (string) ($data['fields']['description'] ?? '');
    ok(str_contains($desc, 'exhibition case back'), 'the first paragraph must be kept, got ' . json_encode($desc));
    ok(str_contains($desc, 'premium black leather strap'), 'the second paragraph must be kept');
    ok(str_contains($desc, "\n\n"), 'the paragraph break must survive, got ' . json_encode($desc));

    send($env, mkImage($from, 'P1'));
    send($env, mkText($from, 'ANALYZE'));
    $data = $env->store->get($from);
    $kept = (string) ($data['analysis']['description'] ?? '');
    ok(str_contains($kept, "\n\n"), 'analysis must keep the paragraph break, got ' . json_encode($kept));
    ok(str_contains($kept, 'premium black leather strap'), 'analysis must keep the second paragraph');
});

t('a short unlabelled note is not mistaken for a description', function () {
    $env = env();
    $from = '15550006002';
    startEn($env, $from);
    send($env, mkText($from, 'need this live by Friday please'));

    $data = $env->store->get($from);
    ok(empty($data['fields']['description']), 'a one-line note must stay a note, got ' . json_encode($data['fields']['description'] ?? null));
});

t('emoji removal keeps paragraph breaks', function () {
    $clean = DescriptionSanitizer::sanitize("First paragraph here with 🔥 emoji.\n\nSecond paragraph with 💎 also.");
    ok(str_contains($clean['text'], "\n\n"), 'the blank line must survive emoji removal, got ' . json_encode($clean['text']));
});

t('DescriptionSanitizer validates short or emoji-laden copy', function () {
    ok(in_array('empty', DescriptionSanitizer::validate(''), true), 'empty');
    ok(in_array('too_short', DescriptionSanitizer::validate('Nice.'), true), 'too short');
    ok(in_array('contains_emoji', DescriptionSanitizer::validate(str_repeat('A real sentence. ', 4) . '🔥'), true), 'emoji');
    ok(in_array('mentions_ai', DescriptionSanitizer::validate('As an AI I wrote this. ' . str_repeat('More words. ', 5)), true), 'AI mention');
});

t('the generated description that reaches the preview has no AI meta or emoji', function () {
    $env = env();
    $from = '15550005001';
    $env->analyzer->payload['description'] = 'As an AI, here is the copy: A steel watch with a black dial. 🔥';
    $data = reachPreview($env, $from);

    $stored = (string) ($data['analysis']['description'] ?? '');
    ok(!str_contains($stored, 'As an AI'), 'AI meta must be stripped in the pipeline: ' . $stored);
    ok(!str_contains($stored, '🔥'), 'emoji must be stripped');
    ok(str_contains($stored, 'A steel watch with a black dial.'), 'real copy kept');
});

// ---------------------------------------------------------------- reliability

echo "— reliability & security\n";

t('duplicate webhook deliveries are processed once', function () {
    $env = env();
    $from = '15550001001';
    startEn($env, $from);
    $dup = mkImage($from, 'T1');
    send($env, $dup);
    $afterFirst = count(FakeWhatsApp::$sent);
    send($env, $dup);

    ok(count(FakeWhatsApp::$sent) === $afterFirst, 'second delivery must be ignored');
    ok(count(FakeWhatsApp::$downloads) === 1, 'media downloaded once');
});

t('a thrown handler error releases the dedup mark so Meta can retry', function () {
    $env = env();
    $from = '15550001002';
    $dup = mkText($from, 'hello');
    $id = $dup['entry'][0]['changes'][0]['value']['messages'][0]['id'];

    FakeWhatsApp::$failBodyContains = 'Send START to begin';
    try {
        send($env, $dup);
    } finally {
        FakeWhatsApp::$failBodyContains = null;
    }
    ok($env->store->get('msg:' . $id) === null, 'dedup mark must be released after a failure');

    $before = count(FakeWhatsApp::$sent);
    send($env, $dup);
    ok(count(FakeWhatsApp::$sent) > $before, 'retry of the same id must run again');
    contains(FakeWhatsApp::bodies(), 'Send START to begin', 'the retry should reply');

    $after = count(FakeWhatsApp::$sent);
    send($env, $dup);
    ok(count(FakeWhatsApp::$sent) === $after, 'a finished delivery must be skipped');
});

t('two concurrent users keep independent submissions', function () {
    $env = env();
    $a = '15550001003';
    $b = '15550001004';
    $da = reachPreview($env, $a, 'USERA');
    $db = reachPreview($env, $b, 'USERB');

    ok($da['state'] === Conversation::STATE_PREVIEW_READY && $db['state'] === Conversation::STATE_PREVIEW_READY, 'both previews ready');
    ok($da['submission_id'] !== $db['submission_id'], 'independent submissions');
    ok($da['epoch'] !== $db['epoch'], 'independent epochs');
});

t('an expired session is reported instead of being reused', function () {
    $env = env();
    $from = '15550001005';
    $data = $env->conv->fresh();
    $data['state'] = Conversation::STATE_COLLECTING;
    $data['expires_at'] = time() - 60;
    $env->store->set($from, $data);

    send($env, mkText($from, 'hello'));
    contains(FakeWhatsApp::bodies(), 'session expired', 'should report expiry');
    ok($env->conv->get($from)['state'] === Conversation::STATE_IDLE, 'session cleared');
});

t('START while collecting warns before discarding work', function () {
    $env = env();
    $from = '15550001006';
    startEn($env, $from);
    send($env, mkImage($from, 'U1'));
    send($env, mkText($from, 'START'));

    contains(FakeWhatsApp::bodies(), 'active product submission', 'should warn about lost work');
    $last = end(FakeWhatsApp::$sent);
    ok(in_array('KEEP_GOING', $last['ids'], true) && in_array('START_OVER', $last['ids'], true), 'both guard options offered');

    send($env, mkInteractive($from, 'KEEP_GOING'));
    contains(FakeWhatsApp::bodies(), 'mid-collection', 'should return to the collection context');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'still collecting after KEEP_GOING');
});

t('a second consecutive START discards the in-progress submission', function () {
    $env = env();
    $from = '15550001008';
    startEn($env, $from);
    send($env, mkImage($from, 'V1'));
    send($env, mkText($from, 'START'));
    send($env, mkText($from, 'START'));

    contains(FakeWhatsApp::bodies(), 'discarded', 'second START should discard and restart');
    $data = $env->store->get($from);
    ok($data['images'] === [], 'previous work discarded');
    ok($data['state'] === Conversation::STATE_COLLECTING, 'restarted at collecting');
});

t('unsupported message types are declined politely', function () {
    $env = env();
    $from = '15550001007';
    startEn($env, $from);
    send($env, mkType($from, 'document'));

    contains(FakeWhatsApp::bodies(), 'I can work with photos', 'should decline the type');
});

t('a saved draft does not block a fresh START', function () {
    $env = env();
    $from = '15550001009';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    send($env, mkText($from, 'START'));
    ok(!in_array('START_OVER', end(FakeWhatsApp::$sent)['ids'] ?? [], true), 'no discard warning for an already-saved draft');
    ok($env->store->get($from)['state'] === Conversation::STATE_COLLECTING, 'new submission started');
});

t('Signature::verify accepts a valid HMAC and rejects a forged one', function () {
    $body = '{"hello":"world"}';
    $secret = 'app-secret-value';
    $good = 'sha256=' . hash_hmac('sha256', $body, $secret);

    ok(Signature::verify($body, $good, $secret), 'valid signature accepted');
    ok(!Signature::verify($body, 'sha256=' . hash_hmac('sha256', $body . 'x', $secret), $secret), 'forged signature rejected');
    ok(!Signature::verify($body, '', $secret), 'missing signature rejected');
    ok(Signature::verify($body, '', ''), 'empty secret disables verification');
});

t('Logger redacts registered secrets and secret-looking keys', function () {
    Logger::registerSecrets(['supersecret-value-12345']);
    $dir = sys_get_temp_dir() . '/wa-log-' . bin2hex(random_bytes(4));
    $log = new Logger($dir, true);
    $log->error('test_event', [
        'access_token' => 'abc',
        'msg' => 'key is supersecret-value-12345 in a message',
        'note' => 'Bearer EAAfake12345678token',
        'corr' => Logger::correlationId('15550000000'),
    ]);

    $file = glob($dir . '/app-*.log')[0] ?? '';
    $content = $file !== '' ? (string) file_get_contents($file) : '';
    ok($content !== '', 'log file written');
    ok(!str_contains($content, 'supersecret-value-12345'), 'registered secret must be redacted');
    ok(!str_contains($content, 'EAAfake12345678'), 'bearer token must be redacted');
    ok(str_contains($content, '[redacted]'), 'redaction marker present');
    ok(str_contains($content, Logger::correlationId('15550000000')), 'correlation id preserved');
});

t('old daily log files are pruned while recent ones stay', function () {
    $dir = sys_get_temp_dir() . '/wa-log-' . bin2hex(random_bytes(4));
    mkdir($dir, 0775, true);
    $old = $dir . '/app-20200101.log';
    file_put_contents($old, "{}\n");
    touch($old, time() - 86400 * 90);
    $recent = $dir . '/app-' . date('Ymd', time() - 86400 * 2) . '.log';
    file_put_contents($recent, "{}\n");

    new Logger($dir, true, 30);

    ok(!file_exists($old), 'a 2020 log must be pruned');
    ok(file_exists($recent), 'a two-day-old log must stay');
    @unlink($recent);
    @unlink($dir . '/.last-prune');
    @rmdir($dir);
});

t('a successful save is logged with the product id and no raw phone', function () {
    $env = env();
    $from = '15550009901';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $file = $env->dir . '/logs/app-' . date('Ymd') . '.log';
    ok(is_file($file), 'the log file must exist');
    $content = (string) file_get_contents($file);
    ok(str_contains($content, 'product_saved'), 'the save must be logged, got ' . $content);
    ok(str_contains($content, '"product_id":'), 'the product id must be logged');
    ok(str_contains($content, '"action":"created"'), 'a new product must be marked created');
    ok(!str_contains($content, $from), 'raw phone numbers must never be logged');
});

t('every catalog message is English-only and non-empty', function () {
    $ref = new ReflectionClass(Messages::class);
    $strings = $ref->getConstant('STRINGS');
    ok(is_array($strings), 'catalog readable');
    foreach ($strings as $key => $entry) {
        ok(is_string($entry), "key {$key} must be a flat string");
        ok(trim($entry) !== '', "key {$key} is empty");
        ok(preg_match('/[\x{0900}-\x{097F}]/u', $entry) !== 1, "key {$key} contains Hindi");
    }
    ok(count($strings) >= 70, 'catalog should be complete, got ' . count($strings));
});

t('escape sequences in the catalog render as real characters', function () {
    $header = Messages::t('preview_header');
    ok(!str_contains($header, '\\u') && !str_contains($header, '\\U'), 'no raw escapes left in: ' . $header);
    ok(str_contains($header, 'PRODUCT PREVIEW'), 'text survives');
    ok(preg_match('/\p{So}/u', $header) === 1, 'emoji decoded in: ' . $header);
});

t('multi-line catalog strings render real newlines, not literal \\n', function () {
    $en = Messages::t('analysis_failed', ['reason' => 'AI HTTP 503']);
    ok(str_contains($en, "\n"), 'analysis_failed should contain a real newline');
    ok(!str_contains($en, '\\n'), 'analysis_failed must not leak literal backslash-n: ' . $en);

    $create = Messages::t('create_failed', ['reason' => 'boom']);
    ok(str_contains($create, "\n") && !str_contains($create, '\\n'), 'create_failed newline: ' . $create);
});

t('checkmark and warning emoji carry the emoji-presentation selector', function () {
    $ack = Messages::t('collect_ack', ['items' => '1 photo']);
    ok(str_contains($ack, "\u{2705}\u{FE0F}"), 'collect_ack must use U+2705 U+FE0F: ' . bin2hex($ack));

    $draft = Messages::t('result_draft', ['title' => 't', 'id' => 1, 'link' => 'x']);
    ok(str_contains($draft, "\u{2705}\u{FE0F}"), 'result_draft must use U+2705 U+FE0F: ' . bin2hex($draft));

    $header = Messages::t('warnings_header');
    ok(str_contains($header, "\u{26A0}\u{FE0F}"), 'warnings_header must use U+26A0 U+FE0F: ' . bin2hex($header));

    $pub = Messages::t('publish_confirm_body', ['title' => 't']);
    ok(str_contains($pub, "\u{26A0}\u{FE0F}"), 'publish_confirm_body must use U+26A0 U+FE0F: ' . bin2hex($pub));
});

t('a batched payload from two senders never crosses recipients', function () {
    $env = env();
    $a = '15550002001';
    $b = '15550002002';

    $m1 = ['from' => $a, 'id' => nextId(), 'type' => 'text', 'text' => ['body' => 'START']];
    $m2 = ['from' => $b, 'id' => nextId(), 'type' => 'text', 'text' => ['body' => 'hello there']];
    $batch = ['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [$m1, $m2]]]]]]];
    send($env, $batch);

    $toA = [];
    $toB = [];
    foreach (FakeWhatsApp::$sent as $s) {
        if ($s['to'] === $a) {
            $toA[] = $s;
        } elseif ($s['to'] === $b) {
            $toB[] = $s;
        }
    }

    ok(count($toA) >= 1 && count($toB) >= 1, 'each sender should get their own reply');
    ok(count($toA) + count($toB) === count(FakeWhatsApp::$sent), 'no reply may go to any other number');

    $idsA = [];
    foreach ($toA as $s) {
        foreach (($s['ids'] ?? []) as $id) {
            $idsA[] = $id;
        }
    }
    ok(in_array('ANALYZE', $idsA, true), 'A should receive the submit button');

    $bodiesB = array_map(static fn (array $s): string => (string) ($s['body'] ?? ''), $toB);
    ok(!str_contains(implode('|', $bodiesB), 'Great! Send everything'), 'A collection prompt must not reach B');
    ok($env->store->get($a)['state'] === Conversation::STATE_COLLECTING, 'A in collecting');
    ok($env->conv->get($b)['state'] === Conversation::STATE_IDLE, 'B untouched');
});

t('no secret is written into a conversation state file', function () {
    $env = env();
    $from = '15550006001';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $raw = (string) file_get_contents($env->store->getFileNameForTests($from));
    foreach (['test-key', 'app-pass-test-fake', 'ck_test_fake_consumer_key', 'cs_test_fake_secret_key'] as $secret) {
        ok(!str_contains($raw, $secret), 'secret "' . $secret . '" leaked into state');
    }
});

// ---------------------------------------------------------------- category picker

echo "— category picker\n";

t('picker links are signed and expire', function () {
    $token = PickerLink::issue('919999999999', 'picker-secret', 600);
    $link = PickerLink::verify($token, 'picker-secret');
    ok(($link['from'] ?? '') === '919999999999', 'the token must carry the sender');
    ok(($link['expires'] ?? 0) > time(), 'the token must carry a future expiry');

    ok(PickerLink::verify($token, 'other-secret') === null, 'a different secret must not verify');
    ok(PickerLink::verify($token . 'x', 'picker-secret') === null, 'a tampered token must not verify');
    ok(PickerLink::verify('garbage', 'picker-secret') === null, 'garbage must not verify');
    ok(PickerLink::verify($token, '') === null, 'an empty secret must never verify');
    ok(PickerLink::verify('', 'picker-secret') === null, 'an empty token must never verify');
});

t('the picker page lists every category and can be searched', function () {
    $taxonomy = Taxonomy::fromFlat([
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 22, 'name' => 'Jacket', 'parent' => 21],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
        ['id' => 41, 'name' => 'Saree', 'parent' => 40],
    ]);

    $options = [];
    foreach ($taxonomy->all() as $node) {
        $path = (array) $node['path'];
        $options[] = [
            'id' => (int) $node['id'],
            'name' => (string) $node['name'],
            'label' => (string) $node['label'],
            'parent_label' => implode(' › ', array_slice($path, 0, -1)),
            'depth' => (int) $node['depth'],
            'root' => (string) $path[0],
            'children' => count($taxonomy->children((int) $node['id'])),
        ];
    }

    $html = PickerPage::render($options, '/pick/token', 22);

    foreach (['Mens', 'Clothing', 'Jacket', 'Womens', 'Saree'] as $name) {
        ok(str_contains($html, $name), 'every category must be listed: ' . $name);
    }
    ok(str_contains($html, 'type="search"'), 'the page must carry a search box');
    ok(str_contains($html, 'name="category_id" value="22"'), 'each option submits its real id');
    ok(str_contains($html, 'name="category_id" value="none"'), 'skipping must be possible');
    ok(str_contains($html, 'class="chip">Suggested'), 'the matcher hint must be marked, not applied');
    ok(str_contains($html, 'Mens › Clothing'), 'the parent path must be shown for context');
    ok(!str_contains($html, '<script src='), 'no external script may be loaded');
    ok(str_contains($html, 'noindex'), 'the page must not be indexed');
});

t('the picker page escapes category names', function () {
    $html = PickerPage::render([[
        'id' => 7,
        'name' => '<img src=x onerror=alert(1)>',
        'label' => '<img src=x onerror=alert(1)>',
        'parent_label' => '',
        'depth' => 0,
        'root' => 'Root',
        'children' => 0,
    ]], '/pick/token');

    ok(!str_contains($html, '<img src=x'), 'a category name must never be injected as HTML');
    ok(str_contains($html, '&lt;img'), 'the name must be escaped instead');
});

t('the picker link is only issued when a secret is configured', function () {
    $off = env();
    ok($off->handler->pickerUrl('15550005001') === '', 'no secret means no link');

    $on = env(['picker_url' => 'https://bot.example.com', 'picker_secret' => 'shh']);
    $url = $on->handler->pickerUrl('15550005001');
    ok(str_starts_with($url, 'https://bot.example.com/pick/'), 'the link must be absolute, got ' . $url);
    $token = substr($url, strlen('https://bot.example.com/pick/'));
    ok(PickerLink::verify($token, 'shh') !== null, 'the link must verify');
});

t('the picker lists the configured parents as numbers, in order', function () {
    $env = env(['picker_url' => 'https://bot.example.com', 'picker_secret' => 'shh', 'category_roots' => ['Watches', 'Bags']]);
    $from = '15550005002';
    collect($env, $from, 'PICK');
    send($env, mkText($from, 'ANALYZE'));

    $last = end(FakeWhatsApp::$sent);
    ok(($last['type'] ?? '') === 'text', 'expected a plain text picker, got ' . ($last['type'] ?? '-'));
    $body = (string) ($last['body'] ?? '');
    contains([$body], '1. Watches', 'the configured order must be kept');
    contains([$body], '2. Bags', 'the configured order must be kept');
    notContains([$body], 'http', 'no browser detour is needed');
    notContains([$body], '3. ', 'parents outside the configured list are not numbered');
});

t('a web pick attaches the chosen category and sends the preview', function () {
    $env = env();
    $from = '15550005003';
    collect($env, $from, 'WEB');
    send($env, mkText($from, 'ANALYZE'));

    $result = $env->handler->applyCategoryPick($from, 9);
    answerTag($env, $from);
    ok(($result['ok'] ?? false) === true, 'the pick must be accepted: ' . json_encode($result));
    ok(($result['label'] ?? '') === 'Bags', 'the label must come back for the page');

    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 9, 'the picked id must be attached');
    ok(($data['category']['source'] ?? '') === 'operator', 'a web pick is operator-sourced');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must follow');
    contains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'the operator must see the preview in chat');
});

t('a web pick of "no category" continues without one', function () {
    $env = env();
    $from = '15550005004';
    collect($env, $from, 'SKIP');
    send($env, mkText($from, 'ANALYZE'));

    $result = $env->handler->applyCategoryPick($from, null);
    answerTag($env, $from);
    ok(($result['ok'] ?? false) === true, 'skipping must be accepted');
    $data = $env->store->get($from);
    ok(!empty($data['category']['skipped']), 'the category must be marked skipped');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must follow');
});

t('a category id that no longer exists is refused', function () {
    $env = env();
    $from = '15550005005';
    collect($env, $from, 'GONE');
    send($env, mkText($from, 'ANALYZE'));

    $result = $env->handler->applyCategoryPick($from, 99999);
    ok(($result['ok'] ?? true) === false, 'an unknown id must be refused');
    ok(($result['reason'] ?? '') === 'unknown_category', 'the reason must say so');
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === null, 'nothing may be attached');
    ok($data['state'] === Conversation::STATE_CLARIFYING, 'the picker stays open');
});

t('a pick is refused once the product is no longer being edited', function () {
    $env = env();
    $from = '15550005006';
    $data = reachPreview($env, $from);
    send($env, mkInteractive($from, act('DRAFT', $data)));

    $result = $env->handler->applyCategoryPick($from, 5);
    ok(($result['ok'] ?? true) === false, 'a saved draft must not be re-categorised by a stale link');
    ok(($result['reason'] ?? '') === 'stale', 'the reason must be stale');
});

t('numbers drill down the tree and 0 walks back up', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 22, 'name' => 'Jacket', 'parent' => 21],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
    ];
    $from = '15550005007';
    collect($env, $from, 'DRILL');
    send($env, mkText($from, 'ANALYZE'));

    send($env, mkText($from, '1'));
    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? []) === [20], '1 must enter Mens, got ' . json_encode($data['category_menu'] ?? null));
    $list = end(FakeWhatsApp::$sent);
    ok(($list['type'] ?? '') === 'list', 'the children must open as a native list, got ' . ($list['type'] ?? '-'));
    ok(in_array('wa_cat:21', $list['ids'] ?? [], true), 'the child must be a tappable row');

    send($env, mkText($from, '0'));
    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? null) === [], '0 must return to the top level');

    send($env, mkText($from, '1'));
    send($env, mkText($from, 'S'));
    answerTag($env, $from);
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 20, 'S must attach the branch itself, got ' . json_encode($data['category']));
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'selecting a branch reaches the preview');
});

t('a leaf picked by number attaches immediately', function () {
    $env = env();
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 22, 'name' => 'Jacket', 'parent' => 21],
    ];
    $from = '15550005008';
    collect($env, $from, 'LEAF');
    send($env, mkText($from, 'ANALYZE'));

    send($env, mkText($from, '1'));
    send($env, mkText($from, '1'));
    send($env, mkText($from, '1'));

    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 22, 'the leaf must attach, got ' . json_encode($data['category']));
    ok(($data['category']['label'] ?? '') === 'Mens > Clothing > Jacket', 'the full path must be kept');
});

t('tapping a native list row walks deeper and a leaf attaches', function () {
    $env = env([
        'category_roots' => ['Men', 'Womens'],
    ]);
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 22, 'name' => 'Jacket', 'parent' => 21],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
    ];
    $from = '15550005010';
    collect($env, $from, 'TAP');
    send($env, mkText($from, 'ANALYZE'));

    send($env, mkInteractive($from, 'wa_cat:20'));
    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? []) === [20], 'the tap must enter Mens');
    $list = end(FakeWhatsApp::$sent);
    ok(($list['type'] ?? '') === 'list', 'the children must be a list');
    ok(in_array('wa_cat:21', $list['ids'] ?? [], true), 'Clothing must be a row');
    ok(in_array('wa_cat_back', $list['ids'] ?? [], true), 'a last page must offer Back');

    send($env, mkInteractive($from, 'wa_cat:21'));
    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? []) === [20, 21], 'the tap must enter Clothing');

    send($env, mkInteractive($from, 'wa_cat:22'));
    answerTag($env, $from);
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 22, 'the leaf must attach, got ' . json_encode($data['category']));
    ok(($data['category']['label'] ?? '') === 'Mens > Clothing > Jacket', 'the full path must be kept');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must follow');
    contains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'the operator must see the preview');
});

t('a level with more than nine children pages through More options and Back', function () {
    $categories = [
        ['id' => 114, 'name' => 'Electronics', 'parent' => 0],
        ['id' => 9, 'name' => 'Bags', 'parent' => 0],
    ];
    for ($i = 1; $i <= 14; $i++) {
        $categories[] = ['id' => 200 + $i, 'name' => 'Gadget ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'parent' => 114];
    }
    $env = env(['category_roots' => ['Electronics', 'Bags']]);
    FakeProducts::$categories = $categories;
    $from = '15550005011';
    collect($env, $from, 'PAGE');
    send($env, mkText($from, 'ANALYZE'));

    send($env, mkInteractive($from, 'wa_cat:114'));
    $first = end(FakeWhatsApp::$sent);
    ok(count($first['ids'] ?? []) === 9, 'a first page must be nine rows, got ' . count($first['ids'] ?? []));
    ok(($first['ids'][0] ?? '') === 'wa_cat_pick:114', 'the first row must offer the parent itself');
    ok(in_array('wa_cat_more:114:1', $first['ids'] ?? [], true), 'the ninth row must lead to the next page');

    send($env, mkInteractive($from, 'wa_cat_more:114:1'));
    $second = end(FakeWhatsApp::$sent);
    ok(($second['type'] ?? '') === 'list', 'the next page must be a list');
    ok(in_array('wa_cat:214', $second['ids'] ?? [], true), 'the last child must be on page two');
    ok(in_array('wa_cat_back', $second['ids'] ?? [], true), 'the last page must offer Back');
    ok(in_array('wa_cat_more:114:0', $second['ids'] ?? [], true), 'page two must offer Previous');
    ok(count($second['ids'] ?? []) === 10, 'seven children, the parent row, Previous and Back, got ' . count($second['ids'] ?? []));

    send($env, mkInteractive($from, 'wa_cat_more:114:0'));
    $backPage = end(FakeWhatsApp::$sent);
    ok(($backPage['type'] ?? '') === 'list', 'Previous must return a list');
    ok(in_array('wa_cat:201', $backPage['ids'] ?? [], true), 'Previous must bring page one back');
    ok(in_array('wa_cat_more:114:1', $backPage['ids'] ?? [], true), 'page one must still offer Next');

    send($env, mkInteractive($from, 'wa_cat_back'));
    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? null) === [], 'Back from the top level must return to the parent list');
    $last = end(FakeWhatsApp::$sent);
    ok(($last['type'] ?? '') === 'text', 'the parent list is a numbered text message');
    contains([(string) ($last['body'] ?? '')], '1. Electronics', 'the numbered parents must come back');

    send($env, mkInteractive($from, 'wa_cat:114'));
    send($env, mkInteractive($from, 'wa_cat_more:114:1'));
    send($env, mkInteractive($from, 'wa_cat:214'));
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 214, 'a page-two leaf must attach, got ' . json_encode($data['category']));
});

t('a list row from another branch is refused', function () {
    $env = env(['category_roots' => ['Men', 'Womens']]);
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
    ];
    $from = '15550005012';
    collect($env, $from, 'STALE');
    send($env, mkText($from, 'ANALYZE'));
    send($env, mkInteractive($from, 'wa_cat:20'));

    send($env, mkInteractive($from, 'wa_cat:40'));
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === null, 'another branch must not attach');
    ok(($data['category_menu']['stack'] ?? []) === [20], 'the current level must stay');
    $last = end(FakeWhatsApp::$sent);
    ok(($last['type'] ?? '') === 'list', 'the current level must be re-sent');
});

t('a native list falls back to a numbered text menu when it cannot be sent', function () {
    $env = env(['category_roots' => ['Men', 'Womens']]);
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
    ];
    $from = '15550005013';
    collect($env, $from, 'NOLIST');
    send($env, mkText($from, 'ANALYZE'));

    FakeWhatsApp::$failList = true;
    send($env, mkText($from, '1'));
    FakeWhatsApp::$failList = false;

    $data = $env->store->get($from);
    ok(($data['category_menu']['stack'] ?? []) === [20], 'the number must still drill down');
    contains(FakeWhatsApp::bodies(), 'Clothing', 'the text fallback must list the children');
    contains(FakeWhatsApp::bodies(), '0 = back', 'the text fallback must explain the controls');

    send($env, mkText($from, '1'));
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 21, 'the number fallback must still attach leaves');
});

t('a native list row title is trimmed to the WhatsApp limit', function () {
    $env = env(['category_roots' => ['Bags']]);
    FakeProducts::$categories = [
        ['id' => 9, 'name' => 'Bags', 'parent' => 0],
        ['id' => 30, 'name' => 'Very Long Category Name That Exceeds Limit', 'parent' => 9],
    ];
    $from = '15550005014';
    collect($env, $from, 'LONG');
    send($env, mkText($from, 'ANALYZE'));
    send($env, mkInteractive($from, 'wa_cat:9'));

    $list = end(FakeWhatsApp::$sent);
    ok(($list['type'] ?? '') === 'list', 'the child must open as a list');
    foreach (($list['titles'] ?? []) as $title) {
        ok(mb_strlen($title) <= 24, 'row titles must stay within 24 characters, got ' . mb_strlen($title));
    }
});

t('the parent itself can be chosen from its own list', function () {
    $env = env(['category_roots' => ['Men', 'Womens']]);
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 21, 'name' => 'Clothing', 'parent' => 20],
        ['id' => 40, 'name' => 'Womens', 'parent' => 0],
    ];
    $from = '15550005015';
    collect($env, $from, 'BRANCH');
    send($env, mkText($from, 'ANALYZE'));
    send($env, mkInteractive($from, 'wa_cat:20'));

    send($env, mkInteractive($from, 'wa_cat_pick:20'));
    answerTag($env, $from);
    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 20, 'the branch must attach, got ' . json_encode($data['category']));
    ok(($data['category']['label'] ?? '') === 'Mens', 'the branch label must be kept');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must follow');
});

t('quick access follows the parents as letters, one per line', function () {
    $env = env(['category_quick' => ['Mens Watches', 'Hand Bag']]);
    FakeProducts::$categories = [
        ['id' => 9, 'name' => 'Bags', 'parent' => 0],
        ['id' => 10, 'name' => 'Hand Bag', 'parent' => 9],
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 23, 'name' => 'Mens Watches', 'parent' => 20],
    ];
    $from = '15550005016';
    collect($env, $from, 'QUICK');
    send($env, mkText($from, 'ANALYZE'));

    $last = end(FakeWhatsApp::$sent);
    ok(($last['type'] ?? '') === 'text', 'the quick list is a text message, got ' . ($last['type'] ?? '-'));
    $body = (string) ($last['body'] ?? '');
    contains([$body], 'Quick access', 'the second message must be quick access');
    contains([$body], "A. Mens Watches", 'the first configured item must be A');
    contains([$body], "B. Hand Bag", 'the second configured item must be B');
});

t('a quick letter attaches the leaf and sends the preview', function () {
    $env = env(['category_quick' => ['Mens Watches', 'Hand Bag']]);
    FakeProducts::$categories = [
        ['id' => 9, 'name' => 'Bags', 'parent' => 0],
        ['id' => 10, 'name' => 'Hand Bag', 'parent' => 9],
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 23, 'name' => 'Mens Watches', 'parent' => 20],
    ];
    $from = '15550005017';
    collect($env, $from, 'LETTER');
    send($env, mkText($from, 'ANALYZE'));
    send($env, mkText($from, 'b'));
    answerTag($env, $from);

    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 10, 'b must attach Hand Bag, got ' . json_encode($data['category']));
    ok(($data['category']['source'] ?? '') === 'operator', 'a letter pick is operator-confirmed');
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'the preview must follow');
    contains(FakeWhatsApp::bodies(), 'PRODUCT PREVIEW', 'the operator must see the preview');
});

t('the quick list caps at thirteen letters and skips parents', function () {
    $categories = [['id' => 1, 'name' => 'Root', 'parent' => 0]];
    $quick = [];
    for ($i = 1; $i <= 14; $i++) {
        $categories[] = ['id' => 100 + $i, 'name' => 'Item ' . $i, 'parent' => 1];
        $quick[] = 'Item ' . $i;
    }
    $env = env(['category_quick' => $quick]);
    FakeProducts::$categories = $categories;
    $from = '15550005018';
    collect($env, $from, 'CAP');
    send($env, mkText($from, 'ANALYZE'));

    $body = (string) (end(FakeWhatsApp::$sent)['body'] ?? '');
    contains([$body], 'M. Item 13', 'the thirteenth item must be M');
    notContains([$body], 'Item 14', 'items past thirteen must be dropped');
});

t('QUICK re-sends only the letter list', function () {
    $env = env(['category_quick' => ['Mens Watches']]);
    FakeProducts::$categories = [
        ['id' => 20, 'name' => 'Mens', 'parent' => 0],
        ['id' => 23, 'name' => 'Mens Watches', 'parent' => 20],
    ];
    $from = '15550005019';
    collect($env, $from, 'REQUICK');
    send($env, mkText($from, 'ANALYZE'));
    $before = count(FakeWhatsApp::$sent);

    send($env, mkText($from, 'QUICK'));
    $last = end(FakeWhatsApp::$sent);
    ok(count(FakeWhatsApp::$sent) === $before + 1, 'exactly one message must be sent');
    contains([(string) ($last['body'] ?? '')], 'Quick access', 'the letter list must come back');
});

t('a typed category still wins and skips the picker', function () {
    $env = env();
    $from = '15550005009';
    collect($env, $from, 'TYPED', 1, 'MRP 1499');
    send($env, mkText($from, 'Category: Bags'));
    send($env, mkText($from, 'ANALYZE'));
    answerTag($env, $from);

    $data = $env->store->get($from);
    ok(($data['category']['id'] ?? null) === 9, 'the typed category must resolve to Bags, got ' . json_encode($data['category']));
    ok($data['state'] === Conversation::STATE_PREVIEW_READY, 'a typed category needs no picker');
});

// -------------------------------------------------- create/update recovery

t('a 500 after create reconciles by submission id instead of duplicating', function () {
    ScriptedProducts::reset();
    $posted = null;
    $lookups = 0;
    ScriptedProducts::$handler = function (string $method, string $path, array $options) use (&$posted, &$lookups) {
        if ($method === 'GET' && $path === 'products') {
            $lookups++;
            if ($lookups === 1) {
                return [];
            }
            $sub = '';
            foreach (($posted['meta_data'] ?? []) as $meta) {
                if (($meta['key'] ?? '') === '_wa_submission_id') {
                    $sub = (string) ($meta['value'] ?? '');
                }
            }

            return [[
                'id' => 2468,
                'status' => 'publish',
                'permalink' => 'https://store.test/product/jaeger/',
                'meta_data' => [['key' => '_wa_submission_id', 'value' => $sub]],
            ]];
        }
        if ($method === 'POST' && $path === 'products') {
            $posted = $options['json'];
            throw new WooRequestException('WooCommerce POST products failed (500): There has been a critical error', 500);
        }
        throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
    };

    $svc = new ScriptedProducts();
    $result = $svc->createProduct(['title' => 'Jaeger Watch', 'description' => 'x'], [], 'publish', 'sub-abc');

    ok((int) $result['id'] === 2468, 'the created product is found again');
    ok(($result['reconciled'] ?? false) === true, 'result is marked reconciled');
    ok(count(ScriptedProducts::requestsFor('POST', 'products')) === 1, 'only one create attempt');

    $post = ScriptedProducts::requestsFor('POST', 'products')[0];
    $fields = (string) ($post['options']['query']['_fields'] ?? '');
    ok(str_contains($fields, 'id') && !str_contains($fields, 'related_ids'), 'create requests only safe fields');

    $recovery = ScriptedProducts::requestsFor('GET', 'products')[1];
    ok(!str_contains((string) ($recovery['options']['query']['_fields'] ?? ''), 'related_ids'), 'lookup avoids related_ids');
    ok((string) ($recovery['options']['query']['after'] ?? '') !== '', 'lookup is bounded by a date window');
});

t('a 500 with no matching product is reported as uncertain', function () {
    ScriptedProducts::reset();
    ScriptedProducts::$handler = function (string $method, string $path, array $options) {
        if ($method === 'POST' && $path === 'products') {
            throw new WooRequestException('WooCommerce POST products failed (500): boom', 500);
        }
        if ($method === 'GET' && $path === 'products') {
            return [];
        }
        throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
    };

    $svc = new ScriptedProducts();
    $message = '';
    try {
        $svc->createProduct(['title' => 'X', 'description' => 'x'], [], 'publish', 'sub-none');
    } catch (\Throwable $e) {
        $message = $e->getMessage();
    }

    ok(str_starts_with($message, 'uncertain:'), 'message starts with uncertain:, got ' . $message);
});

t('a 500 after update is verified by re-reading the product status', function () {
    ScriptedProducts::reset();
    ScriptedProducts::$handler = function (string $method, string $path, array $options) {
        if ($method === 'POST' && $path === 'products/77') {
            throw new WooRequestException('WooCommerce POST products/77 failed (500): boom', 500);
        }
        if ($method === 'GET' && $path === 'products/77') {
            return [
                'id' => 77,
                'status' => 'publish',
                'permalink' => 'https://store.test/product/published/',
                'meta_data' => [],
            ];
        }
        throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
    };

    $svc = new ScriptedProducts();
    $result = $svc->updateProduct(77, ['title' => 'X'], 'publish');

    ok((int) $result['id'] === 77, 'same product returned');
    ok(($result['reconciled'] ?? false) === true, 'update marked reconciled');
    ok((string) $result['status'] === 'publish', 'published status confirmed');

    $post = ScriptedProducts::requestsFor('POST', 'products/77')[0];
    ok(!str_contains((string) ($post['options']['query']['_fields'] ?? ''), 'related_ids'), 'update avoids related_ids');
});

t('a 500 after update that did not change status stays uncertain', function () {
    ScriptedProducts::reset();
    ScriptedProducts::$handler = function (string $method, string $path, array $options) {
        if ($method === 'POST' && $path === 'products/78') {
            throw new WooRequestException('WooCommerce POST products/78 failed (500): boom', 500);
        }
        if ($method === 'GET' && $path === 'products/78') {
            return ['id' => 78, 'status' => 'draft', 'permalink' => null, 'meta_data' => []];
        }
        throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
    };

    $svc = new ScriptedProducts();
    $message = '';
    try {
        $svc->updateProduct(78, ['title' => 'X'], 'publish');
    } catch (\Throwable $e) {
        $message = $e->getMessage();
    }

    ok(str_starts_with($message, 'uncertain:'), 'still uncertain, got ' . $message);
});

t('submission lookup paginates and verifies the meta value', function () {
    ScriptedProducts::reset();
    $calls = 0;
    ScriptedProducts::$handler = function (string $method, string $path, array $options) use (&$calls) {
        if ($method !== 'GET' || $path !== 'products') {
            throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
        }
        $calls++;
        if ($calls === 1) {
            $rows = [];
            for ($i = 1; $i <= 100; $i++) {
                $rows[] = [
                    'id' => 1000 + $i,
                    'status' => 'publish',
                    'permalink' => 'https://store.test/p/' . $i . '/',
                    'meta_data' => [['key' => '_wa_submission_id', 'value' => 'other-' . $i]],
                ];
            }

            return $rows;
        }

        return [[
            'id' => 4321,
            'status' => 'draft',
            'permalink' => 'https://store.test/?p=4321',
            'meta_data' => [['key' => '_wa_submission_id', 'value' => 'want-me']],
        ]];
    };

    $svc = new ScriptedProducts();
    $found = $svc->findBySubmissionId('want-me', 'Jaeger');

    ok($found !== null && (int) $found['id'] === 4321, 'found on the second page');
    ok($calls === 2, 'two pages scanned');

    $first = ScriptedProducts::requestsFor('GET', 'products')[0];
    ok((int) ($first['options']['query']['page'] ?? 0) === 1, 'first page requested first');
});

t('submission lookup falls back to a title search for older products', function () {
    ScriptedProducts::reset();
    $calls = 0;
    ScriptedProducts::$handler = function (string $method, string $path, array $options) use (&$calls) {
        if ($method !== 'GET' || $path !== 'products') {
            throw new \RuntimeException('unexpected ' . $method . ' ' . $path);
        }
        $calls++;
        if ($calls === 1) {
            // The recent-window query failed, so the fallback must run.
            throw new WooRequestException('WooCommerce GET products failed (503): busy', 503);
        }

        return [[
            'id' => 5555,
            'status' => 'publish',
            'permalink' => 'https://store.test/product/old/',
            'meta_data' => [['key' => '_wa_submission_id', 'value' => 'old-sub']],
        ]];
    };

    $svc = new ScriptedProducts();
    $found = $svc->findBySubmissionId('old-sub', 'Old Watch');

    ok($found !== null && (int) $found['id'] === 5555, 'found via title search');

    $search = ScriptedProducts::requestsFor('GET', 'products')[1];
    ok((string) ($search['options']['query']['search'] ?? '') === 'Old Watch', 'search uses the product title');
});

t('bulk image counts are unlimited by default', function () {
    $env = env();
    $from = '15550000990';
    startEn($env, $from);

    $messages = [];
    for ($i = 1; $i <= 12; $i++) {
        $messages[] = mkImage($from, 'UNLIMITED' . $i);
    }
    send($env, batchPayload(...$messages));

    ok(count($env->store->get($from)['images']) === 12, 'all twelve photos must be stored');
    notContains(FakeWhatsApp::bodies(), 'Maximum', 'no cap message may be sent');
});

t('a failed media download is queued and recovered by a later tick', function () {
    $env = env();
    $from = '15550000991';
    startEn($env, $from);

    FakeWhatsApp::$failDownloadIds = ['RETRYME'];
    send($env, mkImage($from, 'RETRYME'));

    ok(count($env->store->get($from)['images']) === 0, 'nothing stored on the failed attempt');
    ok(count($env->store->get($from)['pending_media'] ?? []) === 1, 'the media must be queued');

    FakeWhatsApp::$failDownloadIds = [];
    $state = $env->store->get($from);
    foreach ($state['pending_media'] as $key => $entry) {
        $state['pending_media'][$key]['next_at'] = 0;
    }
    $env->store->set($from, $state);

    $env->handler->tick();

    ok(count($env->store->get($from)['images']) === 1, 'the queued photo must be stored on retry');
    ok(($env->store->get($from)['pending_media'] ?? []) === [], 'the queue must be empty');
});

t('CMS handoff sends real staged video bytes with a unique name', function () {
    $env = env(['cms_mode' => true, 'cms' => new FakeCms()]);
    $from = '15550000992';
    collect($env, $from, 'CMSVID', 1);
    send($env, mkVideo($from, 'CMSVIDEO1'));
    send($env, mkText($from, 'ANALYZE'));

    $videos = array_values(array_filter(FakeCms::$media, static fn (array $m): bool => ($m['type'] ?? '') === 'video'));
    ok(count($videos) === 1, 'the staged clip must reach the CMS');
    ok(str_contains((string) ($videos[0]['name'] ?? ''), 'CMSVIDEO1'), 'the clip name must be unique');
    ok(($videos[0]['base64'] ?? '') !== '', 'the clip bytes must be uploaded');

    $thumbs = array_values(array_filter(FakeCms::$media, static fn (array $m): bool => ($m['type'] ?? '') === 'video_thumb'));
    ok(count($thumbs) === 1, 'a thumbnail must be handed to the CMS for the video');
    ok(str_contains((string) ($thumbs[0]['name'] ?? ''), 'CMSVIDEO1'), 'the thumbnail name must reference the clip');
    ok(($thumbs[0]['base64'] ?? '') !== '', 'the thumbnail bytes must be uploaded');
});

t('margin calculator applies PDF rules and rounds MRP to the nearest 100', function () {
    ok(MarginCalculator::suggestFor(['title' => 'Premium denim maxi dress'], 1499) === 500, 'garments use ₹500');
    ok(MarginCalculator::suggestFor(['title' => 'Designer perfume'], 900) === 1100, 'perfume above 600 uses ₹1,100');
    ok(MarginCalculator::suggestFor(['title' => 'Designer perfume'], 500) === 500, 'perfume at 500 uses ₹500');
    ok(MarginCalculator::suggestFor(['title' => 'Fancy sunglasses'], 900) === 1200, 'sunglasses above 500 use ₹1,200');
    ok(MarginCalculator::suggestFor(['title' => 'Fancy sunglasses'], 500) === 800, 'sunglasses at 500 use ₹800');
    ok(MarginCalculator::suggestFor(['title' => 'Ray-Ban sunglasses'], 900) === 800, 'Ray-Ban overrides sunglasses');
    ok(MarginCalculator::suggestFor(['title' => 'Cheap keychain'], 400) === 300, 'below 500 uses ₹300');
    ok(MarginCalculator::suggestFor(['title' => 'Mystery item'], 899) === null, 'unmatched products ask for margin');
    ok(MarginCalculator::mrp(1499, 500) === 2000, 'MRP rounds up to the next 100');
    ok(MarginCalculator::mrp(5300, 5800) === 11100, 'MRP keeps exact hundreds');
    ok(MarginCalculator::parseMargin('₹1,200') === 1200, 'manual margin accepts currency and separators');
    ok(MarginCalculator::discountPercent(5300, 11100) === 52, 'discount percentage matches the Woo badge');
});

t('margin mode treats the typed price as sale price and derives MRP from the PDF', function () {
    $env = env(['margin_mode' => true]);
    $from = '15550000993';
    $data = reachPreview($env, $from, 'MRG', 1, 'Price 5300');
    $fields = $data['fields'];

    ok(($fields['sale_price'] ?? '') === '5300', 'typed price must be the sale price');
    ok(($fields['margin'] ?? '') === '1000', 'watch margin must be auto-filled');
    ok(($fields['mrp'] ?? '') === '6300', 'MRP must be typed price plus margin');
    ok(($data['margin_source'] ?? '') === 'lookup', 'margin source must be recorded as a lookup');
    contains(FakeWhatsApp::bodies(), 'Sale price: ₹5,300', 'preview must show the sale price');
    contains(FakeWhatsApp::bodies(), 'Margin: ₹1,000', 'preview must show the margin');
    contains(FakeWhatsApp::bodies(), 'MRP: ₹6,300', 'preview must show the derived MRP');
});

t('margin mode asks for a margin when no PDF rule matches', function () {
    $env = env(['margin_mode' => true]);
    $env->analyzer->payload['title'] = 'Mystery Item';
    $env->analyzer->payload['short_description'] = 'An unmatched product';
    $env->analyzer->payload['description'] = 'An unmatched product with no known category.';
    $env->analyzer->payload['category'] = 'Misc';
    $env->analyzer->payload['tags'] = [];
    $from = '15550000994';
    startEn($env, $from);
    send($env, mkImage($from, 'MRGASK1'));
    send($env, mkText($from, 'Price 5300'));
    send($env, mkText($from, 'ANALYZE'));
    answerTag($env, $from);
    send($env, mkText($from, 'NONE'));
    answerTag($env, $from);

    ok(($env->conv->get($from)['state'] ?? '') === Conversation::STATE_CLARIFYING, 'operator should be asked for margin');
    contains(FakeWhatsApp::bodies(), 'Margin — send it like', 'the margin prompt must be shown');

    send($env, mkText($from, 'Margin ₹500'));
    $data = $env->store->get($from);
    ok(($data['fields']['margin'] ?? '') === '500', 'manual margin must be stored');
    ok(($data['fields']['mrp'] ?? '') === '5800', 'manual margin must derive MRP');
    ok(($data['margin_source'] ?? '') === 'manual', 'manual margin source must be recorded');
    contains(FakeWhatsApp::bodies(), 'Discount: 9%', 'preview must show the auto discount percentage');
});

t('CMS handoff carries sale price, margin, and derived MRP', function () {
    $env = env(['cms_mode' => true, 'margin_mode' => true, 'cms' => new FakeCms()]);
    $from = '15550000995';
    collect($env, $from, 'CMSMRG', 1, 'Price 1499');
    send($env, mkText($from, 'ANALYZE'));

    ok(count(FakeCms::$intakes) === 1, 'exactly one CMS intake must be sent');
    $intake = FakeCms::$intakes[0];
    ok(($intake['sale_price'] ?? '') === '1499', 'sale price must reach the CMS');
    ok(($intake['margin'] ?? '') === '1000', 'margin must reach the CMS');
    ok(($intake['mrp'] ?? '') === '2500', 'derived MRP must reach the CMS');
});

// ---------------------------------------------------------------- summary

echo "\n" . str_repeat('─', 60) . "\n";
echo "passed: {$GLOBALS['pass']}   failed: {$GLOBALS['fail']}\n";
if ($GLOBALS['fail'] > 0) {
    echo "failures:\n";
    foreach ($GLOBALS['failures'] as $name) {
        echo "  - {$name}\n";
    }
    exit(1);
}
echo "ALL TESTS PASSED\n";
exit(0);
