<?php

declare(strict_types=1);

namespace App\Webhook;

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
use App\Support\CurlResolver;
use App\Support\Logger;
use App\Util\ImageProcessor;
use App\Util\VideoProcessor;
use App\WhatsApp\Client;
use App\Woo\CategoryService;
use App\Woo\ProductService;
use App\Woo\WooRequestException;

/**
 * WhatsApp conversation state machine for product collection → manual or opt-in
 * automatic AI analysis → validation → preview → draft/publish.
 *
 * v13 highlights:
 *  - Categories auto-attach only at >= 83% confidence against the live store
 *    taxonomy; below that the operator picks one — a numbered short-list of
 *    the curated parents, then native WhatsApp list popups per level (never a
 *    silent Uncategorized guess).
 *  - Audience breaks ties instead of vetoing a unique exact category name.
 *  - Photos and short videos are both accepted. A video is never a product
 *    image: ffmpeg frames feed the vision model, while the clip itself is
 *    uploaded to the WordPress media library and shown in the product
 *    gallery (WooCommerce 11+ `_wc_video_gallery`; VIDEO_EMBED=description
 *    puts it above the copy instead, false keeps it analysis-only).
 *  - One "processing" notice per media burst, then the counted ack after the
 *    sender goes quiet. Copy is singular/plural correct.
 *  - Collection is manual: the user taps Submit & Analyze when done. Auto-analysis
 *    is available only when explicitly enabled.
 *  - One acknowledgement per webhook batch; if a later payload adds media,
 *    the acknowledgement count is updated. Text-only messages do not re-ack.
 *  - Audience is inferred and can always be corrected by the operator.
 *  - Categories are auto-assigned against the live store taxonomy; typed overrides win.
 *  - The final menu is exactly Draft / Cancel / Publish (Publish when enabled).
 *  - A saved draft is resumable: Publish updates the same product.
 */
class Handler
{
    private const IMAGE_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
    private const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/3gpp'];

    /** Deprecated accelerator aliases. Never advertised; DONE is still honoured. */
    private const ANALYZE_COMMANDS = ['ANALYZE', 'DONE', 'FINISH'];
    private const DRAFT_COMMANDS = ['DRAFT', 'SAVE', 'SAVEASDRAFT', 'SAVE AS DRAFT'];
    private const PUBLISH_COMMANDS = ['PUBLISH'];
    private const EDIT_COMMANDS = ['EDIT'];
    private const CANCEL_COMMANDS = ['CANCEL'];
    private const DONE_COMMANDS = ['DONE', 'FINISH'];
    private const DEDUP_FRESH_SECONDS = 90;
    /** A journaled message older than this may be retried by another worker. */
    private const INBOX_STALE_SECONDS = 30;
    private const INBOX_MAX_ATTEMPTS = 3;
    /** A session stuck in an in-flight state longer than this is recovered. */
    private const ANALYZING_STALE_SECONDS = 180;
    private const CREATING_STALE_SECONDS = 300;
    private const INGESTION_NOTIFY_AFTER_SECONDS = 180;

    /** Real child rows per native category list page; the "use this" row and
     *  the navigation row take the other two of the ten WhatsApp allows. */
    private const CATEGORY_PAGE_SIZE = 8;
    private const CATEGORY_PARENTS = ['Bags', 'Electronics', 'Men', 'Women', 'Designer'];
    private const CATEGORY_QUICK = [
        "Men's Shoes", 'Crocs', 'Flip - Flop', 'Mens Watches', 'Mens Sunglasses',
        "Men's Frames", 'Pens', 'Ladies Watches', 'Ladies Sunglasses', "Women's Frames",
        'Designer Watch', 'Dress', 'Hand Bag',
    ];
    /** Letters A–M are free: N is NONE and S selects the branch. */
    private const CATEGORY_QUICK_MAX = 13;

    private const INGESTION_MAX_RETRIES = 8;
    private const INGESTION_BACKOFF_BASE_SECONDS = 5;
    private const INGESTION_BACKOFF_MAX_SECONDS = 600;
    private const DEFAULT_CMS_MEDIA_CONCURRENCY = 3;

    /** Wait for the burst to stop before sending the media count. */
    private int $ackDebounceSeconds;

    /** One "processing" notice per media burst, not one per item. */
    private int $processingNoticeSeconds;

    private Client $whatsapp;
    private Conversation $conversation;
    private JsonStore $store;
    private Analyzer $analyzer;
    private ProductService $products;
    private CategoryService $categoryService;
    private ImageProcessor $images;
    private VideoProcessor $videos;
    private Logger $log;

    private int $maxImages;
    private int $maxImageBytes;
    private int $maxVideos;
    private int $maxVideoBytes;
    private bool $requirePrice;
    private bool $enablePublish;
    private int $sessionHours;

    private int $autoAnalyzeSeconds;
    private bool $autoAnalyzeEnabled;
    private bool $autoAnalyzeInline;
    private int $autoAnalyzeMaxWait;
    private bool $publishConfirm;
    private bool $allowCurrencyMismatch;

    /** Public base URL of this app, used to sign links to the hosted picker. */
    private string $pickerUrl = '';
    private string $pickerSecret = '';
    private int $pickerTtl = 3600;
    private int $mediaTtlSeconds = 259200; // 72h
    private bool $freeSenderOnAnalysis = true;
    private int $cmsMediaConcurrency = self::DEFAULT_CMS_MEDIA_CONCURRENCY;
    private int $ingestionMaxRetries = self::INGESTION_MAX_RETRIES;

    /** Parent categories offered by their number in the first picker message. */
    private array $categoryRoots = self::CATEGORY_PARENTS;

    /** Leaf categories offered by letter in the quick-access message. */
    private array $categoryQuick = self::CATEGORY_QUICK;

    /** Whether clips are uploaded and embedded on the product page. */
    private string $videoMode = 'gallery';

    /** Where clip bytes are parked between collection and product creation. */
    private string $mediaDir = '';

    /** When true, analysis hands the submission to the WordPress CMS; no publishing from chat. */
    private bool $cmsMode = false;

    private bool $ingestionEnabled = true;

    /** When true, handoff queues a self-contained job and frees the sender at once. */
    private bool $ingestionAsync = false;

    private bool $marginMode = false;

    private string $cmsUrl = '';
    private string $cmsToken = '';
    private ?CmsClient $cms = null;

    private ?string $currentFrom = null;

    /** Media items per sender in the payload currently being processed. */
    private array $burstMedia = [];

    public function __construct(
        Client $whatsapp,
        Conversation $conversation,
        JsonStore $store,
        Analyzer $analyzer,
        ProductService $products,
        CategoryService $categoryService,
        ImageProcessor $images,
        Logger $log,
        array $config = [],
        ?VideoProcessor $videos = null,
        ?CmsClient $cms = null
    ) {
        $this->whatsapp = $whatsapp;
        $this->conversation = $conversation;
        $this->store = $store;
        $this->analyzer = $analyzer;
        $this->products = $products;
        $this->categoryService = $categoryService;
        $this->images = $images;
        $this->videos = $videos ?? new VideoProcessor(
            (string) ($config['ffmpeg_path'] ?? 'ffmpeg'),
            max(1, (int) ($config['video_frames'] ?? 3)),
            1024
        );
        $this->log = $log;

        $this->maxImages = max(0, (int) ($config['max_images'] ?? 0));
        $this->maxImageBytes = (int) ($config['max_image_bytes'] ?? 8 * 1024 * 1024);
        $this->maxVideos = max(0, (int) ($config['max_videos'] ?? 0));
        $this->maxVideoBytes = (int) ($config['max_video_bytes'] ?? 16 * 1024 * 1024);
        $this->requirePrice = (bool) ($config['require_price'] ?? true);
        $this->enablePublish = (bool) ($config['enable_publish'] ?? true);
        $this->sessionHours = max(1, (int) ($config['session_hours'] ?? 24));
        $this->autoAnalyzeSeconds = max(0, (int) ($config['auto_analyze_seconds'] ?? 15));
        $this->autoAnalyzeEnabled = (bool) ($config['auto_analyze_enabled'] ?? false);
        $this->autoAnalyzeInline = (bool) ($config['auto_analyze_inline'] ?? true);
        $this->autoAnalyzeMaxWait = max(1, (int) ($config['auto_analyze_max_wait'] ?? 20));
        $this->publishConfirm = (bool) ($config['publish_confirm'] ?? false);
        $this->allowCurrencyMismatch = (bool) ($config['allow_currency_mismatch'] ?? false);
        $this->ackDebounceSeconds = max(0, (int) ($config['ack_debounce_seconds'] ?? 2));
        $this->processingNoticeSeconds = max(0, (int) ($config['processing_notice_seconds'] ?? 30));
        $this->pickerUrl = rtrim((string) ($config['picker_url'] ?? ''), '/');
        $this->pickerSecret = (string) ($config['picker_secret'] ?? '');
        $this->pickerTtl = max(300, (int) ($config['picker_ttl'] ?? 3600));
        if (array_key_exists('category_roots', $config)) {
            $roots = array_values(array_filter(array_map(
                static fn ($name): string => trim((string) $name),
                (array) $config['category_roots']
            ), static fn (string $name): bool => $name !== ''));
            $this->categoryRoots = $roots;
        }
        if (array_key_exists('category_quick', $config)) {
            $quick = array_values(array_filter(array_map(
                static fn ($name): string => trim((string) $name),
                (array) $config['category_quick']
            ), static fn (string $name): bool => $name !== ''));
            $this->categoryQuick = $quick;
        }
        $videoMode = strtolower(trim((string) ($config['video_mode'] ?? 'gallery')));
        $this->videoMode = in_array($videoMode, ['description', 'none'], true) ? $videoMode : 'gallery';
        $this->mediaDir = rtrim((string) ($config['media_dir'] ?? ''), '/');

        $this->cmsMode = (bool) ($config['cms_mode'] ?? false);
        $this->ingestionEnabled = (bool) ($config['ingestion_enabled'] ?? true);
        $this->ingestionAsync = (bool) ($config['ingestion_async'] ?? false);
        $this->cmsMediaConcurrency = max(1, min(8, (int) ($config['cms_media_concurrency'] ?? self::DEFAULT_CMS_MEDIA_CONCURRENCY)));
        $this->ingestionMaxRetries = max(1, min(50, (int) ($config['ingestion_max_retries'] ?? self::INGESTION_MAX_RETRIES)));
        $this->freeSenderOnAnalysis = (bool) ($config['free_sender_on_analysis'] ?? true);
        $this->marginMode = (bool) ($config['margin_mode'] ?? false);
        $this->cmsUrl = rtrim((string) ($config['cms_url'] ?? ''), '/');
        $this->cmsToken = (string) ($config['cms_token'] ?? '');
        $this->cms = $cms;
        if ($this->cmsMode && $this->cms === null && $this->cmsUrl !== '' && $this->cmsToken !== '') {
            $this->cms = new CmsClient($this->cmsUrl, $this->cmsToken);
        }
    }

    /** Absolute URL of the hosted picker for this conversation, or '' when unconfigured. */
    public function pickerUrl(string $from): string
    {
        if ($this->pickerUrl === '' || $this->pickerSecret === '') {
            return '';
        }

        return $this->pickerUrl . '/pick/' . PickerLink::issue($from, $this->pickerSecret, $this->pickerTtl);
    }

    private function marginEnabled(string $from): bool
    {
        return false;
    }

    private function setMarginMode(string $from, bool $enabled): void
    {
        $this->store->set('margin_mode:' . $from, ['enabled' => $enabled]);
    }

    /**
     * Durable webhook journal only: no media download, no AI, no WA sends.
     * Safe to call before returning HTTP 200.
     */
    public function enqueueWebhook(array $payload): void
    {
        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? '') !== 'messages') {
                    continue;
                }
                foreach (($change['value']['messages'] ?? []) as $message) {
                    if (isset($message['status'])) {
                        continue;
                    }
                    $this->journalMessage($message);
                }
            }
        }
    }

    public function handle(array $payload): void
    {
        // Journal first (durable), then process. Tests call handle() directly;
        // production webhook should call enqueueWebhook() and let /tick drain.
        $this->enqueueWebhook($payload);
        $this->drainInbox(null, true);
        $this->drainIngestion();
        $this->drainJobs();
        $this->drainAutoAnalysis();
        $this->drainJobs();
    }

    /**
     * Process conversations whose quiet period elapsed. Safe to call from cron.
     *
     * @param bool $force analyse every collecting conversation with photos now
     * @return int number of conversations analysed
     */
    public function tick(bool $force = false): int
    {
        // The inbox drain is independent of auto-analysis: a cron /tick is the
        // safety net for deliveries whose worker died before finishing.
        $this->drainInbox(null, true);
        $this->drainIngestion();
        $processed = $this->drainJobs();

        foreach ($this->store->allSessions() as $session) {
            $from = (string) ($session['from'] ?? '');
            if ($from !== '') {
                $this->drainPendingMedia($from);
            }
        }

        if (!$force && !$this->autoAnalyzeEnabled && !$this->ingestionAsync) {
            return $processed;
        }

        foreach ($this->store->allSessions() as $session) {
            $from = (string) ($session['from'] ?? '');
            if ($from === '' || ($session['state'] ?? '') !== Conversation::STATE_COLLECTING) {
                continue;
            }
            if (!$this->hasMedia($session)) {
                continue;
            }
            $due = (int) ($session['auto_analyze_at'] ?? 0);
            if (!$force && ($due === 0 || $due > time())) {
                continue;
            }
            $data = $this->conversation->get($from);
            if (($data['state'] ?? '') !== Conversation::STATE_COLLECTING) {
                continue;
            }
            if ($this->freeSenderOnAnalysis) {
                $this->queueAnalysisJob($from, $data, false);
                $processed++;
            } else {
                if ($this->runAnalysis($from)) {
                    $processed++;
                }
            }
        }

        return $processed;
    }

    private function onFailure(array $message, \Throwable $e): void
    {
        $from = (string) ($message['from'] ?? '');
        $this->log->error('unhandled_error', [
            'corr' => $from !== '' ? Logger::correlationId($from) : '-',
            'error' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
            'message_id' => (string) ($message['id'] ?? ''),
        ]);

        // Allow Meta's retry of this delivery to re-run the handler.
        $messageId = (string) ($message['id'] ?? '');
        if ($messageId !== '') {
            $this->store->delete('msg:' . $messageId);
            $this->store->delete('inbox:' . $messageId);
        }

        if ($from === '') {
            return;
        }

        $state = $this->conversation->get($from)['state'] ?? Conversation::STATE_IDLE;
        if ($state === Conversation::STATE_IDLE) {
            return;
        }

        try {
            $this->sendText($from, Messages::t('error_generic'));
        } catch (\Throwable $e2) {
            $this->log->error('notify_failed', ['corr' => Logger::correlationId($from), 'error' => $e2->getMessage()]);
        }
    }

    /**
     * Journal a webhook message before ack. Never downloads media or calls AI.
     */
    private function journalMessage(array $message, bool $retryStale = false): bool
    {
        $from = (string) ($message['from'] ?? '');
        if ($from === '') {
            return false;
        }
        $this->currentFrom = $from;
        $messageId = (string) ($message['id'] ?? '');
        $key = $messageId !== '' ? 'msg:' . $messageId : '';
        $inboxKey = $messageId !== '' ? 'inbox:' . $messageId : '';
        if ($key === '') {
            // No message id: process inline (rare).
            $this->processMessageLocked($from, $message, '');
            return true;
        }

        $seen = $this->store->get($key);
        if ($seen !== null) {
            $age = time() - (int) ($seen['at'] ?? 0);
            $status = (string) ($seen['status'] ?? '');
            $fresh = $status === 'processing' && $age < self::DEDUP_FRESH_SECONDS;
            if ($status === 'done' || ($fresh && !$retryStale)) {
                $this->log->info('webhook_duplicate_skipped', [
                    'corr' => Logger::correlationId($from),
                    'message_id' => $messageId,
                    'status' => $status !== '' ? $status : '?',
                ]);
                $this->store->delete($inboxKey);
                return false;
            }
        }
        $previous = $this->store->get($inboxKey);
        $this->store->set($inboxKey, [
            '__inbox' => true,
            'message' => $message,
            'from' => $from,
            'at' => (int) ($previous['at'] ?? time()),
            'attempts' => (int) ($previous['attempts'] ?? 0) + ($retryStale ? 1 : 0),
        ]);
        $this->store->set($key, ['status' => 'processing', 'at' => time()]);
        $this->maybePrune();
        return true;
    }

    private function onMessage(array $message, bool $retryStale = false): void
    {
        $from = (string) ($message['from'] ?? '');
        if ($from === '') {
            return;
        }
        $messageId = (string) ($message['id'] ?? '');
        $key = $messageId !== '' ? 'msg:' . $messageId : '';
        $inboxKey = $messageId !== '' ? 'inbox:' . $messageId : '';
        if ($key !== '') {
            $seen = $this->store->get($key);
            if ($seen !== null && ($seen['status'] ?? '') === 'done') {
                $this->store->delete($inboxKey);
                return;
            }
            $inbox = $this->store->get($inboxKey);
            if (!is_array($inbox) && !$retryStale) {
                // Not journaled yet (direct call path) — journal first.
                $this->journalMessage($message, false);
                $inbox = $this->store->get($inboxKey);
            }
            if (!is_array($inbox)) {
                return;
            }
        }
        $this->processMessageLocked($from, $message, $messageId);
        if ($inboxKey !== '') {
            $this->store->delete($inboxKey);
        }
    }

    private function processMessageLocked(string $from, array $message, string $messageId): void
    {
        $this->currentFrom = $from;
        $key = $messageId !== '' ? 'msg:' . $messageId : '';
        $inboxKey = $messageId !== '' ? 'inbox:' . $messageId : '';
        $lock = $this->store->lock('sender:' . $from);
        try {
            if ($key !== '') {
                $seen = $this->store->get($key);
                if (($seen['status'] ?? '') === 'done') {
                    $this->store->delete($inboxKey);
                    return;
                }
            }
            $this->processMessage($from, $message, $messageId);
            if ($inboxKey !== '') {
                $this->store->delete($inboxKey);
            }
        } finally {
            $this->store->unlock($lock);
        }
    }

    /**
     * Retry messages a previous worker journaled but never finished.
     *
     * Safe to run concurrently: onMessage() takes the sender lock and checks
     * the done marker again, so a message that actually completed meanwhile is
     * skipped instead of processed twice.
     */
    public function drainInbox(?string $from = null, bool $includeFresh = false): int
    {
        $now = time();
        $processed = 0;
        $senders = [];
        $entries = $this->store->allInbox();

        $this->burstMedia = [];
        foreach ($entries as $entry) {
            $m = is_array($entry['message'] ?? null) ? $entry['message'] : [];
            $sender = (string) ($m['from'] ?? '');
            $type = (string) ($m['type'] ?? '');
            if ($sender !== '' && ($type === 'image' || $type === 'video')) {
                $this->burstMedia[$sender][$type] = ($this->burstMedia[$sender][$type] ?? 0) + 1;
            }
        }

        foreach ($entries as $entry) {
            $message = $entry['message'] ?? null;
            if (!is_array($message)) {
                continue;
            }
            $messageId = (string) ($message['id'] ?? '');
            $sender = (string) ($message['from'] ?? '');
            if ($messageId === '' || ($from !== null && $sender !== $from)) {
                continue;
            }
            if (!$includeFresh && $now - (int) ($entry['at'] ?? 0) < self::INBOX_STALE_SECONDS) {
                continue;
            }

            $seen = $this->store->get('msg:' . $messageId);
            if (($seen['status'] ?? '') === 'done') {
                $this->store->delete('inbox:' . $messageId);
                continue;
            }

            $attempts = (int) ($entry['attempts'] ?? 0);
            if ($attempts >= self::INBOX_MAX_ATTEMPTS) {
                $this->log->error('inbox_gave_up', [
                    'corr' => Logger::correlationId($sender),
                    'message_id' => $messageId,
                    'attempts' => $attempts,
                ]);
                $this->store->delete('inbox:' . $messageId);
                continue;
            }

            $this->log->warn('inbox_retry', [
                'corr' => Logger::correlationId($sender),
                'message_id' => $messageId,
                'type' => (string) ($message['type'] ?? '?'),
                'attempt' => $attempts + 1,
            ]);

            try {
                $this->onMessage($message, true);
                $senders[$sender] = true;
                $processed++;
            } catch (\Throwable $e) {
                $this->log->error('inbox_retry_failed', [
                    'corr' => Logger::correlationId($sender),
                    'message_id' => $messageId,
                    'error' => $e->getMessage(),
                ]);
                try {
                    $this->onFailure($message, $e);
                } catch (\Throwable $ignored) {
                    $this->log->error('inbox_failure_handler_failed', ['message_id' => $messageId, 'error' => $ignored->getMessage()]);
                }
            }
        }

        foreach (array_keys($senders) as $s) {
            try {
                $this->flushAck((string) $s);
            } catch (\Throwable $e) {
                $this->log->warn('ack_failed', ['corr' => Logger::correlationId((string) $s), 'error' => $e->getMessage()]);
            }
        }

        return $processed;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function pendingMediaId(array $entry): string
    {
        $message = is_array($entry['message'] ?? null) ? $entry['message'] : [];
        $node = is_array($message['image'] ?? null) ? $message['image']
            : (is_array($message['video'] ?? null) ? $message['video'] : []);

        return (string) ($node['id'] ?? '');
    }

    /**
     * Normalize legacy numeric queues back into unique keyed entries.
     *
     * @param array<mixed> $pending
     * @return array<string, array<string, mixed>>
     */
    private function dedupePendingMedia(array $pending): array
    {
        $clean = [];
        $seenMedia = [];
        foreach ($pending as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = (string) ($entry['key'] ?? '');
            $mediaId = $this->pendingMediaId($entry);
            $dedupeKey = $key !== '' ? $key : ($mediaId !== '' ? 'media:' . $mediaId : '');
            if ($dedupeKey === '' || isset($clean[$dedupeKey])) {
                continue;
            }
            if ($mediaId !== '') {
                if (isset($seenMedia[$mediaId])) {
                    continue;
                }
                $seenMedia[$mediaId] = true;
            }
            $entry['key'] = $dedupeKey;
            $clean[$dedupeKey] = $entry;
        }

        return $clean;
    }

    /**
     * Keep a media item that could not be handled yet. The queue lives in the
     * conversation, so it survives worker restarts and does not depend on Meta
     * redelivering a webhook that was already acknowledged.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $message
     */
    private function queuePendingMedia(string $from, array $data, array $message, string $kind, string $reason, bool $transient = false): void
    {
        $key = (string) ($message['id'] ?? '');
        if ($key === '') {
            $key = 'media-' . bin2hex(random_bytes(8));
        }
        $pending = $this->dedupePendingMedia((array) ($data['pending_media'] ?? []));
        $mediaId = $this->pendingMediaId(['message' => $message]);
        if ($mediaId !== '') {
            foreach ($pending as $existing) {
                if (is_array($existing) && $this->pendingMediaId($existing) === $mediaId) {
                    return;
                }
            }
        }
        if (isset($pending[$key])) {
            return;
        }
        $pending[$key] = [
            'key' => $key,
            'kind' => $kind,
            'message' => $message,
            'attempts' => 0,
            'next_at' => time() + 10,
            'reason' => $reason,
            'transient' => $transient,
        ];
        $data['pending_media'] = $pending;
        $this->conversation->save($from, $data);
        $this->log->info('media_queued', [
            'corr' => Logger::correlationId($from),
            'kind' => $kind,
            'reason' => $reason,
            'key' => $key,
        ]);
    }

    /** Retry queued media once the conversation is able to accept it again. */
    private function drainPendingMedia(string $from): int
    {
        $processed = 0;
        $lock = $this->store->lock('sender:' . $from);
        try {
            for ($pass = 0; $pass < 100; $pass++) {
                $data = $this->conversation->get($from);
                $pending = $this->dedupePendingMedia((array) ($data['pending_media'] ?? []));
                if ($pending === []) {
                    break;
                }
                $data['pending_media'] = $pending;

                $now = time();
                $entry = null;
                $key = '';
                foreach ($pending as $candidateKey => $candidate) {
                    if (!is_array($candidate)) {
                        unset($pending[$candidateKey]);
                        continue;
                    }
                    if ((int) ($candidate['next_at'] ?? 0) <= $now) {
                        $entry = $candidate;
                        $key = (string) $candidateKey;
                        break;
                    }
                }
                if ($entry === null) {
                    break;
                }

                $state = (string) ($data['state'] ?? Conversation::STATE_IDLE);
                if ($state === Conversation::STATE_ANALYZING || $state === Conversation::STATE_CREATING
                    || $state === Conversation::STATE_INGESTING) {
                    break;
                }

                if ($state === Conversation::STATE_IDLE || $state === Conversation::STATE_DRAFT_SAVED) {
                    try {
                        $this->beginSubmission($from);
                    } catch (\Throwable $e) {
                        $this->log->warn('queued_media_start_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
                    }
                    $fresh = $this->conversation->get($from);
                    $fresh['pending_media'] = $pending;
                    $this->conversation->save($from, $fresh);
                    $data = $fresh;
                }

                $kind = (string) ($entry['kind'] ?? 'image') === 'video' ? 'video' : 'image';
                $bucket = $kind === 'video' ? 'videos' : 'images';
                $message = is_array($entry['message'] ?? null) ? $entry['message'] : [];
                $mediaId = (string) (($message[$kind]['id'] ?? ''));
                $before = count((array) ($data[$bucket] ?? []));

                $this->currentFrom = $from;
                $this->burstMedia[$from][$kind] = max(
                    (int) ($this->burstMedia[$from][$kind] ?? 0),
                    count(array_filter($pending, static fn ($item): bool => is_array($item) && (string) ($item['kind'] ?? '') === $kind))
                );
                $this->onMedia($from, $data, $message, $kind);

                $after = $this->conversation->get($from);
                $queued = (array) ($after['pending_media'] ?? $pending);
                $stored = false;
                foreach ((array) ($after[$bucket] ?? []) as $item) {
                    if (is_array($item) && $mediaId !== '' && (string) ($item['media_id'] ?? '') === $mediaId) {
                        $stored = true;
                        break;
                    }
                }
                if ($stored || count((array) ($after[$bucket] ?? [])) > $before) {
                    unset($queued[$key]);
                    $processed++;
                    $this->log->info('media_queue_item_done', ['corr' => Logger::correlationId($from), 'kind' => $kind, 'key' => $key]);
                } else {
                    $attempts = (int) ($entry['attempts'] ?? 0) + 1;
                    $maxAttempts = !empty($entry['transient']) ? 12 : 5;
                    if ($attempts >= $maxAttempts) {
                        unset($queued[$key]);
                        $this->log->error('media_queue_gave_up', ['corr' => Logger::correlationId($from), 'kind' => $kind, 'key' => $key]);
                    } else {
                        $queued[$key] = $entry;
                        $queued[$key]['attempts'] = $attempts;
                        $queued[$key]['next_at'] = time() + min(60, 10 * $attempts);
                        $queued[$key]['reason'] = 'retry';
                    }
                }
                $after['pending_media'] = $queued;
                $this->conversation->save($from, $after);
            }
        } finally {
            $this->store->unlock($lock);
        }

        return $processed;
    }

    private function notifySafely(string $from, string $text, string $context): void
    {
        try {
            $this->sendText($from, $text);
        } catch (\Throwable $e) {
            $this->log->warn('notify_failed', [
                'corr' => Logger::correlationId($from),
                'context' => $context,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function processMessage(string $from, array $message, string $messageId): void
    {
        $data = $this->conversation->get($from);

        if (!empty($data['expired'])) {
            $this->deleteMediaFiles($data);
            $this->conversation->reset($from);
            $this->sendText($from, Messages::t('session_expired', ['hours' => $this->sessionHours]));
            $this->finishMessage($messageId);

            return;
        }

        $state = (string) ($data['state'] ?? Conversation::STATE_IDLE);

        if (isset($message['type'])) {
            switch ($message['type']) {
                case 'text':
                    $this->onText($from, $data, trim((string) ($message['text']['body'] ?? '')));
                    break;
                case 'image':
                    $this->onImage($from, $data, $message);
                    break;
                case 'video':
                    $this->onVideo($from, $data, $message);
                    break;
                case 'interactive':
                    $this->onInteractive($from, $data, $message);
                    break;
                case 'audio':
                case 'document':
                case 'sticker':
                case 'location':
                case 'contacts':
                case 'reaction':
                    if ($state !== Conversation::STATE_IDLE) {
                        $this->sendText($from, Messages::t('unsupported_type'));
                    }
                    break;
                default:
                    if ($state !== Conversation::STATE_IDLE) {
                        $this->sendText($from, Messages::t('unsupported_type'));
                    }
                    break;
            }
        }

        $this->finishMessage($messageId);
    }

    private function finishMessage(string $messageId): void
    {
        if ($messageId !== '') {
            $this->store->set('msg:' . $messageId, ['status' => 'done', 'at' => time()]);
        }
    }

    // ------------------------------------------------------- auto-analysis

    private function drainAutoAnalysis(): void
    {
        // Manual FINISH/ANALYZE is queued immediately; auto-analyze only when enabled.
        if (!$this->autoAnalyzeEnabled) {
            return;
        }
        foreach ($this->dueSessions() as $from) {
            $data = $this->conversation->get($from);
            $this->queueAnalysisJob($from, $data, false);
        }
    }

    private function queueAnalysisJob(string $from, array $data, bool $explicit): void
    {
        if (($data['state'] ?? '') !== Conversation::STATE_COLLECTING || !$this->hasMedia($data)) {
            if ($explicit) {
                $this->sendText($from, Messages::t('analyze_requires_media'));
            }
            return;
        }
        $ref = $this->submissionRef($data);
        $data['submission_id'] = $ref;
        $data['ref'] = $ref;
        $data['state'] = Conversation::STATE_ANALYZING;
        $data['analyzing_at'] = time();
        $data['auto_analyze_at'] = 0;
        $data['from'] = $from;
        $this->store->set('job:' . $ref, [
            '__job' => true,
            'kind' => 'analyze',
            'ref' => $ref,
            'from' => $from,
            'created_at' => time(),
            'updated_at' => time(),
            'next_at' => 0,
            'attempts' => 0,
            'explicit' => $explicit,
            'data' => $data,
        ]);
        $this->log->info('analysis_job_enqueued', ['corr' => Logger::correlationId($from), 'ref' => $ref]);

        if ($this->freeSenderOnAnalysis) {
            $pendingMedia = $data['pending_media'] ?? [];
            $this->conversation->reset($from);
            $fresh = $this->conversation->fresh();
            $fresh['state'] = Conversation::STATE_COLLECTING;
            $fresh['submission_id'] = bin2hex(random_bytes(8));
            $fresh['epoch'] = substr($fresh['submission_id'], 0, 6);
            $fresh['created_at'] = time();
            if ($pendingMedia !== []) {
                $fresh['pending_media'] = $pendingMedia;
            }
            $this->conversation->save($from, $fresh);
            $this->notifySafely($from, "✅ Got it (Ref #" . strtoupper(substr($ref,0,8)) . "). Processing in background — send next product now. I'll message you if I need price/tag.", 'analysis_queued');
            return;
        }

        $this->conversation->save($from, $data);
        if ($explicit) {
            $this->notifySafely($from, Messages::t('analyzing'), 'analysis_queued');
        }
    }

    /** @return array<int, string> senders whose quiet period elapsed */
    private function dueSessions(): array
    {
        $now = time();
        $out = [];
        foreach ($this->store->allSessions() as $session) {
            $from = (string) ($session['from'] ?? '');
            if ($from === '' || ($session['state'] ?? '') !== Conversation::STATE_COLLECTING) {
                continue;
            }
            if (!$this->hasMedia($session)) {
                continue;
            }
            $due = (int) ($session['auto_analyze_at'] ?? 0);
            if ($due > 0 && $due <= $now) {
                $out[] = $from;
            }
        }

        return $out;
    }

    private function nextDueAt(): ?int
    {
        $next = null;
        foreach ($this->store->allSessions() as $session) {
            if (($session['state'] ?? '') !== Conversation::STATE_COLLECTING || !$this->hasMedia($session)) {
                continue;
            }
            $due = (int) ($session['auto_analyze_at'] ?? 0);
            if ($due > 0 && ($next === null || $due < $next)) {
                $next = $due;
            }
        }

        return $next;
    }

    /**
     * Analyse one conversation. Returns true when an analysis actually ran.
     *
     * The sender lock must be held for the whole read-analysis-write cycle.
     * Auto-analysis and cron /tick used to run outside it, which let a media
     * webhook append photos during the (slow) AI call; the analysis then saved
     * its stale snapshot over them, permanently losing the new media.
     *
     * @param bool $lockHeld true when the caller already holds sender:<from>
     */
    private function runAnalysis(string $from, bool $lockHeld = false): bool
    {
        if ($lockHeld) {
            return $this->runAnalysisLocked($from);
        }

        $lock = $this->store->lock('sender:' . $from);
        try {
            return $this->runAnalysisLocked($from);
        } finally {
            $this->store->unlock($lock);
        }
    }

    private function runAnalysisLocked(string $from): bool
    {
        $claim = 'analyze:' . $from;
        if (!$this->store->claim($claim, 300)) {
            return false;
        }

        try {
            $data = $this->conversation->get($from);
            $this->currentFrom = $from;

            if (($data['state'] ?? '') !== Conversation::STATE_COLLECTING) {
                return false;
            }

            if (!$this->hasMedia($data)) {
                $data['auto_analyze_at'] = 0;
                $this->conversation->save($from, $data);
                // Explicit DONE/ANALYZE deserves a reply even with no media.
                $this->sendText($from, Messages::t('analyze_requires_media'));

                return false;
            }

            $this->analyzeStep($from, $data);

            return true;
        } finally {
            $this->store->releaseClaim($claim);
        }
    }

    /**
     * Recover a session left in an in-flight state by a worker that was killed.
     *
     * The webhook responded 200 before doing the work, so a PHP timeout or OOM
     * leaves state=analyzing/creating behind forever. Previously that made the
     * bot reject every subsequent photo with "Analyzing…" and the submission
     * could never be completed.
     */
    private function recoverStaleState(string $from, array &$data): string
    {
        $state = (string) ($data['state'] ?? Conversation::STATE_IDLE);
        $now = time();

        if ($state === Conversation::STATE_ANALYZING) {
            // Older sessions predate analyzing_at; fall back to updated_at so a
            // genuinely running analysis is not interrupted.
            $started = (int) ($data['analyzing_at'] ?? 0) ?: (int) ($data['updated_at'] ?? 0);
            if ($started > 0 && ($now - $started) > self::ANALYZING_STALE_SECONDS) {
                $data['state'] = Conversation::STATE_COLLECTING;
                $data['analyzing_at'] = 0;
                $data['auto_analyze_at'] = 0;
                $this->conversation->save($from, $data);
                $this->log->warn('stale_analyzing_recovered', ['corr' => Logger::correlationId($from)]);

                return Conversation::STATE_COLLECTING;
            }
        }

        if ($state === Conversation::STATE_CREATING) {
            $started = (int) ($data['creating_at'] ?? 0) ?: (int) ($data['updated_at'] ?? 0);
            if (empty($data['product']) && $started > 0 && ($now - $started) > self::CREATING_STALE_SECONDS) {
                $data['state'] = !empty($data['draft_product'])
                    ? Conversation::STATE_DRAFT_SAVED
                    : (!empty($data['analysis']) ? Conversation::STATE_PREVIEW_READY : Conversation::STATE_COLLECTING);
                $data['creating_at'] = 0;
                $this->conversation->save($from, $data);
                $this->log->warn('stale_creating_recovered', [
                    'corr' => Logger::correlationId($from),
                    'state' => $data['state'],
                ]);

                return (string) $data['state'];
            }
        }

        return $state;
    }

    private function handleMarginCommand(string $from, array $data, string $arg): void
    {
        $upper = mb_strtoupper($arg, 'UTF-8');
        if (in_array(($data['state'] ?? ''), [Conversation::STATE_ANALYZING, Conversation::STATE_CREATING], true)) {
            $this->sendText($from, Messages::t('action_not_allowed'));

            return;
        }

        $this->setMarginMode($from, false);
        if (($data['state'] ?? '') !== Conversation::STATE_IDLE) {
            unset($data['fields']['margin'], $data['margin'], $data['margin_source']);
            $before = trim((string) ($data['mrp_before_margin'] ?? ''));
            $sale = trim((string) ($data['fields']['sale_price'] ?? $data['fields']['price'] ?? ''));
            if ($before !== '') {
                $data['fields']['mrp'] = $before;
                $data['fields']['price'] = $before;
            } elseif ($sale !== '') {
                $data['fields']['mrp'] = $sale;
                $data['fields']['price'] = $sale;
            }
            unset($data['mrp_before_margin'], $data['base_price'], $data['fields']['base_price']);
            $data = $this->resolvePrices($data);
            $data['pending_questions'] = array_values(array_filter(
                $data['pending_questions'] ?? [],
                static fn (array $q): bool => ($q['field'] ?? '') !== 'margin'
            ));
            $this->conversation->save($from, $data);
            if ($data['state'] === Conversation::STATE_CLARIFYING && $data['pending_questions'] === []) {
                $this->validateAndPreview($from, $data);

                return;
            }
            if ($data['state'] === Conversation::STATE_CLARIFYING) {
                $this->sendClarifyQuestions($from, $data);

                return;
            }
            if ($data['state'] === Conversation::STATE_PREVIEW_READY) {
                $this->sendText($from, Messages::t('margin_disabled'));
                $this->sendText($from, $this->previewText($data));

                return;
            }
        }

        $this->sendText($from, Messages::t('margin_disabled'));
    }

    // ------------------------------------------------------------------ text

    private function onText(string $from, array $data, string $text): void
    {
        if ($text === '') {
            return;
        }

        // Resume parked background job needing input (price/tag/sku) when sender is idle/fresh.
        $resumed = $this->maybeResumeParkedJob($from, $data, $text);
        if (is_array($resumed)) {
            $data = $resumed;
        }

        $upper = mb_strtoupper($text, 'UTF-8');
        $state = $this->recoverStaleState($from, $data);

        if ($upper === 'START') {
            $this->handleStart($from, $data);

            return;
        }
        if ($upper === 'HELP') {
            $this->sendText($from, Messages::t($this->cmsMode || $this->ingestionEnabled ? 'help_cms' : 'help'));

            return;
        }
        if (preg_match('/^MARGIN(?:\s+(.*))?$/iu', $text, $match) === 1) {
            $this->handleMarginCommand($from, $data, trim((string) ($match[1] ?? '')));

            return;
        }
        if ($this->ingestionEnabled) {
            $blocked = array_merge(self::DRAFT_COMMANDS, self::PUBLISH_COMMANDS, self::CANCEL_COMMANDS);
            if (in_array($upper, $blocked, true)) {
                $this->sendText($from, Messages::t('action_not_allowed'));

                return;
            }
            if ($upper === 'RETRY') {
                $this->processIngestion($from);

                return;
            }
        }
        if (in_array($upper, self::CANCEL_COMMANDS, true)) {
            if ($state === Conversation::STATE_IDLE) {
                $this->sendText($from, Messages::t('idle_nudge'));
            } elseif ($state === Conversation::STATE_CREATING) {
                $this->sendText($from, Messages::t('action_not_allowed'));
            } else {
                $this->cancel($from);
            }

            return;
        }
        if ($upper === 'RETRY') {
            $this->handleRetry($from, $data);

            return;
        }

        // Operator correction of the audience is always allowed once a product
        // is in progress, and must win over inference.
        if (preg_match('/^(?:audience|gender)\s*[:\-]?\s*(.+)$/iu', $text, $m) && $state !== Conversation::STATE_IDLE) {
            $this->applyAudience($from, $data, trim($m[1]));

            return;
        }

        switch ($state) {
            case Conversation::STATE_IDLE:
                $this->sendText($from, Messages::t('idle_nudge'));
                return;

            case Conversation::STATE_LANG_SELECT:
                // Sessions created before the bot went English-only can still
                // be sitting in this state; treat them as collecting.
                $data['state'] = Conversation::STATE_COLLECTING;
                $this->conversation->save($from, $data);
                $this->onCollectingText($from, $data, $text);
                return;

            case Conversation::STATE_COLLECTING:
                if (in_array($upper, self::ANALYZE_COMMANDS, true)) {
                    $this->queueAnalysisJob($from, $data, true);
                    return;
                }
                $this->onCollectingText($from, $data, $text);
                return;

            case Conversation::STATE_ANALYZING:
                $this->sendText($from, Messages::t('analyzing'));
                return;

            case Conversation::STATE_CREATING:
                if (!empty($data['product'])) {
                    // Product exists but the result message never reached the user.
                    $this->sendText($from, Messages::t('already_created'));
                    $this->sendResult($from, $data, $data['product']);
                    $this->deleteMediaFiles($data);
                    $this->conversation->reset($from);

                    return;
                }
                $this->sendText($from, Messages::t('action_not_allowed'));
                return;

            case Conversation::STATE_CLARIFYING:
                $this->onClarifyAnswer($from, $data, $text);
                return;

            case Conversation::STATE_EDITING:
                $this->onEditingText($from, $data, $text, $upper);
                return;

            case Conversation::STATE_PREVIEW_READY:
                $this->onPreviewText($from, $data, $upper, $text);
                return;

            case Conversation::STATE_DRAFT_SAVED:
                $this->onDraftSavedText($from, $data, $upper);
                return;

            case Conversation::STATE_INGESTING:
                $this->processIngestion($from);
                return;
        }
    }

    // ---------------------------------------------------------------- start

    private function handleStart(string $from, array $data): void
    {

        if (($data['state'] ?? Conversation::STATE_IDLE) === Conversation::STATE_IDLE) {
            $this->beginSubmission($from);

            return;
        }

        if (!empty($data['start_pending']) && !$this->conversation->hasMeaningfulWork($data)) {
            $this->beginSubmission($from);

            return;
        }

        if (!empty($data['start_pending'])) {
            // Second explicit START while active → discard and restart.
            $this->sendText($from, Messages::t('start_discarded'));
            $this->beginSubmission($from);

            return;
        }

        if ($this->conversation->hasMeaningfulWork($data)) {
            $data['start_pending'] = true;
            $this->conversation->save($from, $data);
            $this->sendButtons(
                $from,
                Messages::t('start_guard_warning'),
                [
                    ['id' => 'START_OVER', 'title' => Messages::t('btn_start_over')],
                    ['id' => 'KEEP_GOING', 'title' => Messages::t('btn_keep')],
                ]
            );

            return;
        }

        // Active but empty submission → silently restart.
        $this->beginSubmission($from);
    }

    private function beginSubmission(string $from): void
    {
        $fresh = $this->conversation->fresh();
        $fresh['state'] = Conversation::STATE_COLLECTING;
        $fresh['submission_id'] = bin2hex(random_bytes(8));
        $fresh['epoch'] = substr($fresh['submission_id'], 0, 6);
        $fresh['created_at'] = time();
        $this->conversation->save($from, $fresh);

        $this->sendButtons(
            $from,
            Messages::t($this->ingestionEnabled ? 'ingestion_collect_instructions' : 'collect_instructions'),
            [
                ['id' => 'ANALYZE', 'title' => Messages::t('btn_analyze_now')],
            ]
        );
    }

    // -------------------------------------------------------------- collecting

    private function onCollectingText(string $from, array $data, string $text): void
    {
        $data = $this->absorbText($data, $text);
        $data['text_lines'][] = $text;

        // A text-only submission still gets analysed; if there is no photo the
        // analysis step asks for one instead of inventing a product.
        $data = $this->markActivity($data);
        $this->persistWithAck($from, $data);
    }

    private function onImage(string $from, array $data, array $message): void
    {
        $this->onMedia($from, $data, $message, 'image');
    }

    private function onVideo(string $from, array $data, array $message): void
    {
        $this->onMedia($from, $data, $message, 'video');
    }

    /**
     * Accept one photo or one video.
     *
     * Photos become product images. Videos never do — WooCommerce product media
     * is image-only — so a video is stored as a video and its frames are kept
     * aside for the vision model. The two buckets are counted separately all
     * the way to the acknowledgement and the preview.
     */
    private function onMedia(string $from, array $data, array $message, string $kind): void
    {
        $isVideo = $kind === 'video';
        $bucket = $isVideo ? 'videos' : 'images';
        $state = $this->recoverStaleState($from, $data);

        if ($state === Conversation::STATE_IDLE) {
            $this->log->warn('media_rejected', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => 'idle',
            ]);
            $this->sendText($from, Messages::t('idle_nudge'));

            return;
        }
        if ($state === Conversation::STATE_ANALYZING || $state === Conversation::STATE_CREATING
            || $state === Conversation::STATE_DRAFT_SAVED || $state === Conversation::STATE_INGESTING) {
            $reason = $state === Conversation::STATE_DRAFT_SAVED ? 'draft_saved_busy' : $state;
            $this->log->info('media_queued_busy', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => $reason,
            ]);
            $this->queuePendingMedia($from, $data, $message, $kind, $reason);
            $text = $state === Conversation::STATE_CREATING || $state === Conversation::STATE_INGESTING
                ? 'creating_draft'
                : ($state === Conversation::STATE_ANALYZING ? 'analyzing' : 'draft_exists_use_start');
            $this->notifySafely($from, Messages::t($text), 'media_queued_busy');

            return;
        }

        $node = $message[$kind] ?? [];
        if (!is_array($node)) {
            $node = [];
        }

        $mediaId = (string) ($node['id'] ?? '');
        $mime = strtolower((string) ($node['mime_type'] ?? ($isVideo ? 'video/mp4' : 'image/jpeg')));
        $caption = trim((string) ($node['caption'] ?? ''));
        $invalidKey = $isVideo ? 'video_invalid' : 'image_invalid';

        if ($mediaId === '') {
            $this->log->warn('media_rejected', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => 'missing_media_id',
            ]);
            $this->sendText($from, Messages::t($invalidKey));

            return;
        }
        if (!in_array($mime, $isVideo ? self::VIDEO_MIMES : self::IMAGE_MIMES, true)) {
            $this->log->warn('media_rejected', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => 'mime',
                'mime' => $mime,
            ]);
            $this->sendText($from, Messages::t($invalidKey));

            return;
        }
        foreach ($data[$bucket] as $existing) {
            if (($existing['media_id'] ?? '') === $mediaId) {
                $this->log->info('duplicate_media_ignored', [
                    'corr' => Logger::correlationId($from),
                    'media_id' => $mediaId,
                    'kind' => $kind,
                ]);

                return;
            }
        }

        $limit = $isVideo ? $this->maxVideos : $this->maxImages;
        if ($limit > 0 && count($data[$bucket]) >= $limit) {
            $this->log->warn('media_rejected', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => 'limit',
                'limit' => $limit,
                'count' => count($data[$bucket]),
            ]);
            $this->sendText($from, Messages::t($isVideo ? 'video_limit' : 'image_limit', [
                'max' => $limit,
                'unit' => Messages::plural($limit, $isVideo ? ['video', 'videos'] : ['photo', 'photos']),
            ]));

            return;
        }

        // Tell the user immediately that the media landed. Downloading and
        // re-encoding takes ~1s per item; without this the chat looks dead.
        try {
            $this->sendProcessingNotice($from, $data, $kind);
        } catch (\Throwable $e) {
            $this->log->warn('processing_notice_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
        }

        // A caption is a detail line, not decoration: "MRP 1499" as a caption
        // must reach the same parser as typed text.
        if ($caption !== '') {
            $data = $this->absorbText($data, $caption);
            $data['text_lines'][] = $caption;
        }

        try {
            $bytes = $this->whatsapp->downloadMedia($mediaId);
        } catch (\Throwable $e) {
            $this->log->warn('media_download_failed', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'error' => $e->getMessage(),
            ]);
            $this->queuePendingMedia($from, $data, $message, $kind, 'download_failed', CurlResolver::isTransientNetworkFailure($e));
            $this->notifySafely($from, Messages::t($isVideo ? 'video_download_failed' : 'image_download_failed'), 'media_download_failed');

            return;
        }

        $maxBytes = $isVideo ? $this->maxVideoBytes : $this->maxImageBytes;
        if (strlen($bytes) > $maxBytes) {
            $this->log->warn('media_rejected', [
                'corr' => Logger::correlationId($from),
                'kind' => $kind,
                'reason' => 'too_large',
                'bytes' => strlen($bytes),
                'limit' => $maxBytes,
            ]);
            $this->sendText($from, Messages::t($isVideo ? 'video_too_large' : 'image_too_large', [
                'maxMb' => (int) ceil($maxBytes / 1024 / 1024),
            ]));

            return;
        }

        if ($isVideo) {
            $data = $this->storeVideo($from, $data, $bytes, $mime, $mediaId);
        } else {
            $data = $this->storePhoto($from, $data, $bytes, $mime, $mediaId);
        }

        if ($data === []) {
            return;
        }

        if ($state === Conversation::STATE_PREVIEW_READY) {
            // New media invalidates the preview: re-analyse the full set.
            $data['state'] = Conversation::STATE_COLLECTING;
        }

        $data = $this->markActivity($data);
        $this->persistWithAck($from, $data, $this->ackDebounceSeconds);
    }

    /**
     * Store one photo as a product image. Returns [] when it was rejected
     * (the operator has already been told why).
     */
    private function submissionRef(array $data): string
    {
        $ref = trim((string) ($data['submission_id'] ?? $data['ref'] ?? ''));
        if ($ref === '') {
            $ref = bin2hex(random_bytes(8));
        }
        return $ref;
    }

    private function submissionMediaDir(string $ref): string
    {
        $base = $this->mediaDir !== '' ? $this->mediaDir : rtrim(sys_get_temp_dir(), '/') . '/wa-media';
        $dir = $base . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $ref);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    private function storePhoto(string $from, array $data, string $bytes, string $mime, string $mediaId): array
    {
        try {
            $processed = $this->images->process($bytes, $mime, $mediaId);
        } catch (\Throwable $e) {
            $this->log->warn('image_process_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
            $this->sendText($from, Messages::t('image_invalid'));

            return [];
        }

        // Content-level dedupe: the same photo forwarded under a new media id
        // must not become a second gallery image.
        $hash = hash('sha256', (string) $processed['base64']);
        if (isset($data['image_hashes'][$hash])) {
            $this->log->info('duplicate_image_content_ignored', ['corr' => Logger::correlationId($from)]);
            $this->sendText($from, Messages::t('image_duplicate'));

            return [];
        }

        $ref = $this->submissionRef($data);
        $dir = $this->submissionMediaDir($ref);
        $name = (string) ($processed['name'] ?? ($mediaId . '.jpg'));
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '', $name);
        if ($safe === '') { $safe = 'image.jpg'; }
        $file = $dir . '/' . substr(hash('sha256', $mediaId . $hash), 0, 16) . '-' . $safe;
        if (@file_put_contents($file, base64_decode((string) $processed['base64'])) === false) {
            $this->log->warn('image_store_failed', ['corr' => Logger::correlationId($from), 'file' => $file]);
            $this->sendText($from, Messages::t('image_invalid'));
            return [];
        }

        $data['images'][] = [
            'media_id' => $mediaId,
            'name' => $name,
            'mime' => (string) ($processed['mime'] ?? $mime),
            'file' => $file,
            'sha256' => $hash,
            'bytes' => strlen($bytes),
            'at' => time(),
        ];
        $data['image_hashes'][$hash] = $mediaId;
        $this->log->info('photo_stored', [
            'corr' => Logger::correlationId($from),
            'media_id' => $mediaId,
            'file' => $file,
            'bytes' => strlen($bytes),
            'count' => count($data['images']),
        ]);

        return $data;
    }

    /**
     * Store one video as-is for display. The vision model analyses photos only,
     * so the clip is never decoded with ffmpeg and no frames enter the state.
     * Returns [] when the video was rejected.
     */
    private function storeVideo(string $from, array $data, string $bytes, string $mime, string $mediaId): array
    {
        $hash = hash('sha256', $bytes);
        if (isset($data['video_hashes'][$hash])) {
            $this->log->info('duplicate_video_content_ignored', ['corr' => Logger::correlationId($from)]);
            $this->sendText($from, Messages::t('video_duplicate'));

            return [];
        }

        $file = $this->videoMode !== 'none' ? $this->persistVideoFile($bytes, $mime, $mediaId, $this->submissionRef($data)) : '';

        $data['videos'][] = [
            'media_id' => $mediaId,
            'mime' => $mime,
            'bytes' => strlen($bytes),
            'file' => $file,
            'frames' => 0,
            'at' => time(),
        ];
        $data['video_hashes'][$hash] = $mediaId;
        $this->log->info('video_stored', [
            'corr' => Logger::correlationId($from),
            'media_id' => $mediaId,
            'bytes' => strlen($bytes),
            'frames' => 0,
            'count' => count($data['videos']),
        ]);

        return $data;
    }

    /**
     * Park the clip on disk so product creation never depends on WhatsApp
     * media expiry. Returns '' when the write failed (the clip is then
     * analysis-only instead of blocking the submission).
     */
    private function persistVideoFile(string $bytes, string $mime, string $mediaId, string $ref = ''): string
    {
        $dir = $ref !== '' ? $this->submissionMediaDir($ref) : ($this->mediaDir !== '' ? $this->mediaDir : rtrim(sys_get_temp_dir(), '/') . '/wa-media');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->log->warn('video_file_staging_failed', ['corr' => Logger::correlationId($this->currentFrom ?? ''), 'dir' => $dir]);
            return '';
        }

        $ext = match ($mime) {
            'video/quicktime' => 'mov',
            'video/3gpp', 'video/3gp' => '3gp',
            default => 'mp4',
        };
        $file = $dir . '/' . preg_replace('/[^a-zA-Z0-9]/', '', $mediaId) . '-' . substr(hash('sha256', $bytes), 0, 16) . '.' . $ext;
        if (@file_put_contents($file, $bytes) === false) {
            return '';
        }

        return $file;
    }

    /**
     * The clips to hand to ProductService at creation time.
     *
     * @param array<string, mixed> $data
     * @return array<int, array{name: string, mime: string, base64: string}>
     */
    private function videoUploadEntries(array $data): array
    {
        if ($this->videoMode === 'none') {
            return [];
        }

        $out = [];
        foreach ((array) ($data['videos'] ?? []) as $video) {
            if (!is_array($video)) {
                continue;
            }
            $file = (string) ($video['file'] ?? '');
            if ($file === '' || !is_file($file)) {
                continue;
            }
            $bytes = @file_get_contents($file);
            if ($bytes === false || $bytes === '') {
                continue;
            }
            $out[] = [
                'name' => 'video-' . preg_replace('/[^a-zA-Z0-9]/', '', (string) ($video['media_id'] ?? '0')),
                'mime' => (string) ($video['mime'] ?? 'video/mp4'),
                'base64' => base64_encode($bytes),
            ];
        }

        return $out;
    }

    /** Remove the staged clip files of a conversation before it is reset. */
    private function deleteMediaFiles(array $data): void
    {
        $base = $this->mediaDir !== '' ? $this->mediaDir : rtrim(sys_get_temp_dir(), '/') . '/wa-media';
        $ref = preg_replace('/[^a-zA-Z0-9_-]/', '', $this->submissionRef($data));
        $refDir = $base . '/' . $ref;
        if ($ref !== '' && is_dir($refDir)) {
            foreach (glob($refDir . '/*') ?: [] as $file) {
                if (is_file($file)) { @unlink($file); }
            }
            @rmdir($refDir);
            return;
        }
        foreach ((array) ($data['videos'] ?? []) as $video) {
            if (!is_array($video)) {
                continue;
            }
            $file = (string) ($video['file'] ?? '');
            if ($file !== '' && str_starts_with($file, $base) && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Save the collection state. The acknowledgement is flushed once the whole
     * webhook payload has been processed (or when a later payload adds media),
     * so the count is not frozen at the first item of a batch.
     */
    private function persistWithAck(string $from, array $data, int $debounce = 0): void
    {
        $data['ack_pending'] = true;
        if ($debounce > 0) {
            $data['ack_due_at'] = time() + $debounce;
        }
        $this->conversation->save($from, $data);
    }

    /**
     * Send one "processing" notice per media burst, before the download.
     * WhatsApp cannot edit or delete a sent message, so this must never fire
     * once per item — and it must not say "photo" when five arrive.
     */
    private function sendProcessingNotice(string $from, array &$data, string $kind = 'image'): void
    {
        $now = time();
        $last = (int) ($data['processing_notice_at'] ?? 0);
        $inBurst = $last > 0 && ($now - $last) < $this->processingNoticeSeconds;

        // One notice per burst. Counts cover the whole burst, not just the
        // message that happened to arrive first: a payload carrying photos and
        // a video says so in one sentence, and a batch of five is plural from
        // the start — never "Got the photo" followed by corrections.
        $photos = count($data['images'] ?? []) + (int) ($this->burstMedia[$from]['image'] ?? 0);
        $videos = count($data['videos'] ?? []) + (int) ($this->burstMedia[$from]['video'] ?? 0);

        if ($inBurst) {
            return;
        }

        $data['processing_notice_at'] = $now;

        if ($photos > 0 && $videos > 0) {
            $this->conversation->save($from, $data);
            $this->sendText($from, Messages::t('media_processing', [
                'items' => $this->mediaKindPhrase($photos, $videos),
            ]));

            return;
        }

        $plural = ($kind === 'video' ? $videos : $photos) >= 2;

        $key = $kind === 'video'
            ? ($plural ? 'videos_processing' : 'video_processing')
            : ($plural ? 'photos_processing' : 'photo_processing');

        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t($key));
    }

    /** Send an acknowledgement when the media count has changed. */
    private function flushAck(string $from): void
    {
        // Media arrives as separate webhooks, so wait for the burst to stop
        // before reporting a count. Bounded: a stuck session must not pin this
        // worker, and the ack is still sent when the bound is hit.
        $deadline = microtime(true) + 5.0;

        while (true) {
            $wait = 0.0;
            $lock = $this->store->lock('sender:' . $from);
            try {
                $data = $this->conversation->get($from);
                if (empty($data['ack_pending'])) {
                    return;
                }

                $due = (int) ($data['ack_due_at'] ?? 0);
                $now = time();
                if ($due > $now && microtime(true) < $deadline) {
                    $wait = (float) ($due - $now);
                } else {
                    $this->flushAckNow($from, $data);

                    return;
                }
            } finally {
                $this->store->unlock($lock);
            }

            if ($wait <= 0) {
                return;
            }
            sleep(max(1, min(2, (int) ceil($wait))));
        }
    }

    /** Send the pending acknowledgement. The caller holds the sender lock. */
    private function flushAckNow(string $from, array $data): void
    {
        $media = count($data['images'] ?? []) + count($data['videos'] ?? []);
        // Older sessions stored the photo-only counter under another name.
        $lastAcked = (int) ($data['last_ack_media'] ?? $data['last_ack_images'] ?? -1);
        $alreadyAcked = !empty($data['acked']);
        $shouldAck = !$alreadyAcked || $media > $lastAcked;

        $data['ack_pending'] = false;
        $data['ack_due_at'] = 0;
        if ($shouldAck) {
            $data['acked'] = true;
            $data['last_ack_media'] = $media;
        }
        $this->conversation->save($from, $data);

        if (!$shouldAck) {
            return;
        }

        $this->sendAck($from, $data);
    }

    /** Record activity and schedule analysis. Returns the updated data. */
    private function markActivity(array $data): array
    {
        $data['last_activity_at'] = time();
        $data['collect_seq'] = (int) ($data['collect_seq'] ?? 0) + 1;
        $data['auto_analyze_at'] = $this->autoAnalyzeEnabled
            ? time() + $this->autoAnalyzeSeconds
            : 0;

        return $data;
    }

    /** Send the collection acknowledgement (the caller owns de-duplication). */
    private function sendAck(string $from, array $data): void
    {
        $this->sendButtons($from, Messages::t('collect_ack', [
            'items' => $this->mediaPhrase($data),
        ]), [
            ['id' => 'ANALYZE', 'title' => Messages::t('btn_analyze_now')],
        ]);
    }

    /** True when the submission holds at least one photo or one video. */
    private function hasMedia(array $data): bool
    {
        return count($data['images'] ?? []) > 0 || count($data['videos'] ?? []) > 0;
    }

    /**
     * "1 photo", "3 photos", "2 photos and 1 video" — never "photo(s)".
     *
     * @param array<string, mixed> $data
     */
    private function mediaPhrase(array $data): string
    {
        $photos = count($data['images'] ?? []);
        $videos = count($data['videos'] ?? []);
        $parts = [];

        if ($photos > 0) {
            $parts[] = $photos . ' ' . Messages::plural($photos, ['photo', 'photos']);
        }
        if ($videos > 0) {
            $parts[] = $videos . ' ' . Messages::plural($videos, ['video', 'videos']);
        }

        return implode(' and ', $parts);
    }

    /**
     * "photo and video", "photos and videos", "photos and video" — the noun
     * phrase for a burst notice, without counts.
     */
    private function mediaKindPhrase(int $photos, int $videos): string
    {
        $parts = [];

        if ($photos > 0) {
            $parts[] = Messages::plural($photos, ['photo', 'photos']);
        }
        if ($videos > 0) {
            $parts[] = Messages::plural($videos, ['video', 'videos']);
        }

        return implode(' and ', $parts);
    }

    // ---------------------------------------------------------------- analyze

    private function analyzeStep(string $from, array $data): void
    {
        $hasPhotos = count($data['images'] ?? []) > 0;
        $hasVideos = count($data['videos'] ?? []) > 0;

        if (!$hasPhotos && !$hasVideos) {
            $data['state'] = Conversation::STATE_COLLECTING;
            $data['auto_analyze_at'] = 0;
            $this->conversation->save($from, $data);
            $this->sendText($from, Messages::t('analyze_requires_media'));

            return;
        }

        $data['state'] = Conversation::STATE_ANALYZING;
        $data['analyzing_at'] = time();
        $data['auto_analyze_at'] = 0;
        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t('analyzing'));

        $aiImages = [];
        foreach (array_slice($data['images'], 0, 1) as $img) {
            $file = (string) ($img['file'] ?? '');
            if (!empty($img['base64'])) {
                $aiImages[] = $this->images->forAnalysis($img);
                continue;
            }
            if ($file !== '' && is_file($file)) {
                $bytes = @file_get_contents($file);
                if (is_string($bytes) && $bytes !== '') {
                    $aiImages[] = $this->images->forAnalysis([
                        'name' => (string) ($img['name'] ?? basename($file)),
                        'mime' => (string) ($img['mime'] ?? 'image/jpeg'),
                        'base64' => base64_encode($bytes),
                    ]);
                }
            }
        }

        // Frames are how the vision model reads a video; they are never added to
        // the product gallery. Video-only submissions still analyse this way.
        foreach ($data['video_frames'] ?? [] as $frame) {
            if (($frame['base64'] ?? '') === '') {
                continue;
            }
            $aiImages[] = [
                'name' => (string) ($frame['name'] ?? 'video-frame.jpg'),
                'mime' => (string) ($frame['mime'] ?? 'image/jpeg'),
                'base64' => (string) $frame['base64'],
            ];
        }
        $input = $data['fields'];
        if (!empty($data['text_lines'])) {
            $input['text'] = implode("\n", $data['text_lines']);
        }

        $hints = [];
        try {
            $taxonomy = $this->categoryService->taxonomy();
            $hints = $taxonomy?->flattenForPrompt(120) ?? [];
        } catch (\Throwable $e) {
            $this->log->warn('taxonomy_hints_unavailable', [
                'corr' => Logger::correlationId($from),
                'error' => $e->getMessage(),
            ]);
        }

        $startedAt = microtime(true);
        try {
            $analysis = $this->analyzer->analyze($aiImages, $input, $hints);
        } catch (\Throwable $e) {
            $this->log->error('analysis_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
            $data['state'] = Conversation::STATE_COLLECTING;
            $data['analyzing_at'] = 0;
            $data['auto_analyze_at'] = 0;
            $this->conversation->save($from, $data);
            $this->sendButtons($from, Messages::t('analysis_failed', ['reason' => $e->getMessage()]), [
                ['id' => 'ANALYZE', 'title' => Messages::t('btn_analyze_now')],
            ]);

            return;
        }

        $this->log->info('analysis_complete', [
            'corr' => Logger::correlationId($from),
            'images' => count($aiImages),
            'hints' => count($hints),
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        // User-provided facts always win over AI suggestions.
        foreach (['title', 'description', 'short_description'] as $field) {
            if (!empty($data['fields'][$field])) {
                $analysis[$field] = $data['fields'][$field];
                $analysis['generated_fields'] = array_values(array_diff($analysis['generated_fields'] ?? [], [$field]));
            }
        }
        if (!empty($data['fields']['category'])) {
            $analysis['category'] = $data['fields']['category'];
            $analysis['generated_fields'] = array_values(array_diff($analysis['generated_fields'] ?? [], ['category']));
        }
        if (!empty($data['fields']['mrp'])) {
            $analysis['mrp'] = $data['fields']['mrp'];
            $analysis['price'] = $data['fields']['mrp'];
        }
        if (!empty($data['fields']['sale_price'])) {
            $analysis['sale_price'] = $data['fields']['sale_price'];
        }
        if (!empty($data['fields']['currency'])) {
            $analysis['currency'] = $data['fields']['currency'];
        }

        // Copy cleanup: no AI meta, no emojis, no markup. Report what changed.
        $descClean = DescriptionSanitizer::sanitize((string) ($analysis['description'] ?? ''));
        $analysis['description'] = $descClean['text'];
        $shortClean = DescriptionSanitizer::sanitize((string) ($analysis['short_description'] ?? ''));
        $analysis['short_description'] = $shortClean['text'];
        $copyIssues = array_values(array_unique(array_merge($descClean['issues'], $shortClean['issues'])));
        if ($copyIssues !== []) {
            $analysis['copy_issues'] = $copyIssues;
        }

        // Audience: AI hint, then linguistic markers, then category path.
        $audience = Audience::infer(
            $analysis,
            $data['text_lines'] ?? [],
            (string) ($analysis['category_path'] ?? '')
        );
        $data['audience'] = [
            'value' => $audience['value'],
            'source' => $audience['source'],
            'confidence' => $audience['confidence'],
        ];

        // A new analysis invalidates an automatic category: the product copy or
        // gallery may have changed. Operator/typed categories are always kept.
        $categorySource = (string) ($data['category']['source'] ?? '');
        if (empty($data['fields']['category'])
            && in_array($categorySource, ['taxonomy', 'fallback', 'auto_skipped', 'api_failed', 'empty'], true)) {
            $data['category'] = [
                'id' => null,
                'name' => '',
                'label' => '',
                'path' => [],
                'confidence' => 0.0,
                'source' => '',
                'skipped' => false,
            ];
        }

        $data['analysis'] = $analysis;
        $data['raw_text'] = implode("\n", $data['text_lines'] ?? []);
        $data['text_lines'] = [];
        $data['analyzed_lines'] = 0;
        $data['analyzed_seq'] = (int) ($data['collect_seq'] ?? 0);
        $data['state'] = Conversation::STATE_COLLECTING;
        $data['analyzing_at'] = 0;
        $data['acked'] = false;
        $data['ack_pending'] = false;
        $data['last_ack_images'] = -1;
        $data['auto_analyze_at'] = 0;
        $this->conversation->save($from, $data);

        $this->resolveCategoryThenValidate($from, $data);
    }

    private function resolveCategoryThenValidate(string $from, array $data): void
    {
        $data = $this->resolvePrices($data);
        $analysis = $data['analysis'] ?? [];
        $audience = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);

        if ($this->cmsMode || $this->ingestionEnabled) {
            $this->cmsResolveCategory($from, $data);

            return;
        }

        // An explicit category from the operator always wins, including when it
        // is corrected later from the preview. If it cannot be resolved we keep
        // the typed name (with no invented id) rather than silently overriding
        // the operator with an automatic match.
        $typed = trim((string) ($data['fields']['category'] ?? ''));
        if ($typed !== '') {
            if (in_array(mb_strtoupper($typed, 'UTF-8'), ['NONE', 'SKIP'], true)) {
                $data['category'] = [
                    'id' => null,
                    'name' => '',
                    'label' => '',
                    'path' => [],
                    'confidence' => 0.0,
                    'skipped' => true,
                    'source' => 'user',
                ];
                $this->conversation->save($from, $data);
                $this->validateAndPreview($from, $data);

                return;
            }

            $resolved = $this->categoryService->resolveTyped($typed, $audience);
            if ($resolved !== null && $resolved['confidence'] >= 0.55) {
                $data['category'] = $this->categoryRow($resolved, 'typed');
                $data['analysis']['category'] = $resolved['name'];
            } else {
                $data['category'] = [
                    'id' => null,
                    'name' => $typed,
                    'label' => $typed,
                    'path' => [],
                    'confidence' => (float) ($resolved['confidence'] ?? 0.0),
                    'source' => 'typed',
                    'skipped' => false,
                ];
            }

            $this->conversation->save($from, $data);
            $this->validateAndPreview($from, $data);

            return;
        }

        // Category resolution against the store's real taxonomy.
        $hasCategory = ($data['category']['id'] ?? null) !== null
            || !empty($data['category']['skipped'])
            || trim((string) ($data['category']['name'] ?? '')) !== '';

        if ($hasCategory) {
            $this->conversation->save($from, $data);
            $this->validateAndPreview($from, $data);

            return;
        }

        $taxonomy = null;
        try {
            $taxonomy = $this->categoryService->taxonomy();
        } catch (\Throwable $e) {
            $this->log->warn('category_fetch_failed', [
                'corr' => Logger::correlationId($from),
                'error' => $e->getMessage(),
            ]);
        }

        if ($taxonomy === null) {
            // No live taxonomy means we cannot attach a real id. Do not invent
            // one and do not block the operator with a question: continue
            // without a category and surface that in the preview.
            $data['category'] = [
                'id' => null,
                'name' => '',
                'label' => '',
                'path' => [],
                'confidence' => 0.0,
                'skipped' => true,
                'source' => 'api_failed',
            ];
            $this->conversation->save($from, $data);
            $this->validateAndPreview($from, $data);

            return;
        }

        if ($taxonomy->count() === 0) {
            // The store answered but has no categories at all. There is no real
            // id to attach and nothing to pick from, so continue without one
            // instead of showing an empty picker.
            $data['category'] = [
                'id' => null,
                'name' => '',
                'label' => '',
                'path' => [],
                'confidence' => 0.0,
                'skipped' => true,
                'source' => 'empty',
            ];
            $this->conversation->save($from, $data);
            $this->validateAndPreview($from, $data);

            return;
        }

        // The category is never attached automatically. The matcher only
        // proposes; a human picks from the store's full tree — in the hosted
        // picker (searchable) or by number in chat (drill-down). Anything else
        // risks publishing into a plausible-but-wrong bucket.
        $suggestion = null;
        try {
            $match = $this->categoryService->autoAssign($analysis, $audience);
            if ($match !== null && !in_array((string) ($match['reason'] ?? ''), ['fallback', 'fallback-root'], true)) {
                $suggestion = $match;
            } else {
                // A fallback root is a guess, not a suggestion. The short-list
                // is only used for the "closest match" hint.
                $suggestion = $this->categoryService->productCandidates($analysis, $audience, 3)[0] ?? null;
            }
        } catch (\Throwable $e) {
            $this->log->warn('category_suggest_failed', [
                'corr' => Logger::correlationId($from),
                'error' => $e->getMessage(),
            ]);
        }

        $data['category'] = [
            'id' => null,
            'name' => '',
            'label' => '',
            'path' => [],
            'confidence' => (float) ($suggestion['confidence'] ?? 0.0),
            'skipped' => false,
            'source' => 'pending_pick',
        ];
        $data['category_suggestion'] = $suggestion === null ? null : [
            'id' => (int) $suggestion['id'],
            'label' => (string) $suggestion['label'],
            'confidence' => (float) ($suggestion['confidence'] ?? 0.0),
        ];
        $data['category_menu'] = ['stack' => []];
        $data['pending_questions'] = [[
            'field' => 'category',
            'kind' => 'picker',
            'key' => 'missing_category',
            'vars' => ['ai' => $this->categoryHint($analysis)],
        ]];
        $data['state'] = Conversation::STATE_CLARIFYING;
        $this->conversation->save($from, $data);
        $this->log->info('category_pick_requested', [
            'corr' => Logger::correlationId($from),
            'suggested' => (string) ($data['category_suggestion']['label'] ?? ''),
            'suggested_confidence' => (float) ($data['category_suggestion']['confidence'] ?? 0.0),
            'analysis_category' => (string) ($analysis['category'] ?? ''),
            'audience' => $audience,
            'taxonomy_count' => $taxonomy->count(),
            'picker' => $this->pickerUrl !== '' && $this->pickerSecret !== '',
        ]);
        $this->sendCategoryPicker($from, $data);
    }

    /**
     * In CMS mode the operator does not pick a category in chat. The AI label
     * (or a typed override) is stored as a hint; the CMS row is editable.
     */
    private function cmsResolveCategory(string $from, array $data): void
    {
        $typed = trim((string) ($data['fields']['category'] ?? ''));
        if (in_array(mb_strtoupper($typed, 'UTF-8'), ['NONE', 'SKIP'], true)) {
            $data['category'] = [
                'id' => null,
                'name' => '',
                'label' => '',
                'path' => [],
                'confidence' => 0.0,
                'source' => 'user',
                'skipped' => true,
            ];
        } elseif ($typed !== '') {
            $data['category'] = [
                'id' => null,
                'name' => $typed,
                'label' => $typed,
                'path' => [],
                'confidence' => 1.0,
                'source' => 'typed',
                'skipped' => false,
            ];
        } else {
            $analysis = $data['analysis'] ?? [];
            $audience = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);
            $match = null;
            try {
                $match = $this->categoryService->autoAssign($analysis, $audience);
            } catch (\Throwable $e) {
                $this->log->warn('cms_category_match_failed', [
                    'corr' => Logger::correlationId($from),
                    'error' => $e->getMessage(),
                ]);
            }
            if ($match !== null && !in_array((string) ($match['reason'] ?? ''), ['fallback', 'fallback-root'], true)) {
                $data['category'] = $this->categoryRow($match, 'auto');
            } else {
                $data['category'] = [
                    'id' => null,
                    'name' => '',
                    'label' => '',
                    'path' => [],
                    'confidence' => 0.0,
                    'source' => 'none',
                    'skipped' => true,
                ];
            }
            $data['cms_category_ai_hint'] = trim((string) ($analysis['category'] ?? ''));
        }

        $data['pending_questions'] = [];
        $data['state'] = Conversation::STATE_COLLECTING;
        $this->conversation->save($from, $data);
        $this->validateAndPreview($from, $data);
    }

    /**
     * Human label for the category question: the model's suggestion when it
     * made one, otherwise the product title.
     *
     * @param array<string, mixed> $analysis
     */
    private function categoryHint(array $analysis): string
    {
        $hint = trim((string) ($analysis['category'] ?? ''));
        if ($hint === '') {
            $hint = trim((string) ($analysis['title'] ?? ''));
        }

        return $hint !== '' ? mb_substr($hint, 0, 60) : '-';
    }

    /**
     * @param array{id: int, name: string, label: string, path: array<int, string>, confidence: float} $row
     * @return array<string, mixed>
     */
    private function categoryRow(array $row, string $source): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'label' => (string) ($row['label'] ?? $row['name']),
            'path' => $row['path'] ?? [],
            'confidence' => (float) ($row['confidence'] ?? 0.0),
            'source' => $source,
            'skipped' => false,
        ];
    }

    /**
     * Snapshot version of validateAndPreview: no session persistence.
     * Returns updated $data; may send clarification/preview messages to $from.
     */
    private function validateAndPreviewSnapshot(string $from, array $data): array
    {
        $data = $this->resolvePrices($data);

        if (!$this->hasMedia($data)) {
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->sendText($from, Messages::t('need_media'));
            return $data;
        }

        $questions = $this->validationQuestions($data);
        if ($questions !== []) {
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->sendClarifyQuestions($from, $data);
            return $data;
        }

        if ($this->ingestionEnabled || $this->cmsMode) {
            $data['state'] = Conversation::STATE_INGESTING;
            $data['approved_at'] = $data['approved_at'] ?: time();
            return $data; // caller will turn into ingest job
        }

        $data['state'] = Conversation::STATE_PREVIEW_READY;
        $this->sendText($from, $this->previewText($data));
        $this->sendActions($from, $data);
        return $data;
    }

    // ---------------------------------------------------------------- prices

    /** Normalize MRP / sale price and fetch the store currency once. */
    private function resolvePrices(array $data): array
    {
        $analysis = $data['analysis'] ?? [];
        $fields = $data['fields'];

        $mrpRaw = (string) ($fields['mrp'] ?? $fields['price'] ?? $analysis['mrp'] ?? $analysis['price'] ?? '');
        $saleRaw = (string) ($fields['sale_price'] ?? $analysis['sale_price'] ?? '');

        $parsedMrp = PriceNormalizer::parse($mrpRaw, true);
        $parsedSale = PriceNormalizer::parse($saleRaw, true);

        $pair = PriceNormalizer::pair(
            $parsedMrp['amount'] ?? $mrpRaw,
            $parsedSale['amount'] ?? $saleRaw
        );

        if ($pair['mrp'] !== '') {
            $data['fields']['mrp'] = $pair['mrp'];
            $data['fields']['price'] = $pair['mrp'];
        }
        if ($pair['sale'] !== '') {
            $data['fields']['sale_price'] = $pair['sale'];
        } elseif (($data['fields']['sale_price'] ?? '') !== '' && in_array('sale_not_below_mrp', $pair['issues'], true)) {
            unset($data['fields']['sale_price']);
        }
        $priceIssues = array_merge(
            (array) ($data['price_issues'] ?? []),
            (array) ($data['mrp_fetch_conflicts'] ?? []),
            $pair['issues']
        );
        $priceIssues = array_values(array_unique($priceIssues));
        if ($priceIssues !== []) {
            $data['price_issues'] = $priceIssues;
        }

        $currency = strtoupper(trim((string) ($fields['currency'] ?? '')));
        if ($currency === '') {
            $currency = (string) ($parsedMrp['currency'] ?? '');
        }
        if ($currency === '') {
            $currency = (string) ($parsedSale['currency'] ?? '');
        }
        if ($currency === '') {
            $currency = strtoupper((string) ($analysis['currency'] ?? ''));
        }
        if ($currency !== '') {
            $data['currency'] = $currency;
            $data['fields']['currency'] = $currency;
        }

        if (empty($data['currency_checked'])) {
            $data['currency_checked'] = true;
            try {
                $data['store_currency'] = (string) ($this->products->storeCurrency() ?? '');
            } catch (\Throwable $e) {
                $data['store_currency'] = '';
            }
        }

        $storeCurrency = strtoupper((string) ($data['store_currency'] ?? ''));
        $data['currency_issue'] = '';
        if ($currency !== '' && $storeCurrency !== '' && $currency !== $storeCurrency && !$this->allowCurrencyMismatch) {
            $data['currency_issue'] = 'mismatch';
        }

        unset($data['fields']['margin'], $data['margin'], $data['margin_source'], $data['mrp_before_margin']);

        return $data;
    }

    // ------------------------------------------------------------- validation

    /**
     * @return array<int, array<string, mixed>> remaining questions
     */
    private function validationQuestions(array $data): array
    {
        $analysis = $data['analysis'] ?? [];
        $fields = $data['fields'];
        $questions = [];

        $title = trim((string) ($fields['title'] ?? $analysis['title'] ?? ''));
        if ($title === '') {
            $questions[] = ['field' => 'title', 'key' => 'missing_title'];
        }

        $description = trim((string) ($fields['description'] ?? $analysis['description'] ?? ''));
        if ($description === '') {
            $questions[] = ['field' => 'description', 'key' => 'missing_description'];
        }

        $mrp = trim((string) ($fields['mrp'] ?? $fields['price'] ?? ''));
        if ($mrp === '') {
            if ($this->requirePrice) {
                $questions[] = ['field' => 'mrp', 'key' => 'missing_price'];
            }
        } elseif (PriceNormalizer::format($mrp) === null) {
            $questions[] = ['field' => 'mrp', 'key' => 'price_invalid', 'vars' => ['raw' => $mrp]];
        }

        $sale = trim((string) ($fields['sale_price'] ?? ''));
        if ($sale !== '') {
            if (PriceNormalizer::format($sale) === null) {
                $questions[] = ['field' => 'sale_price', 'key' => 'sale_invalid', 'vars' => ['raw' => $sale]];
            } elseif ($mrp !== '' && (float) $sale >= (float) $mrp) {
                $questions[] = ['field' => 'sale_price', 'key' => 'sale_not_below_mrp'];
            }
        }

        // Margin is handled in CMS, not WhatsApp flow.

        // Category no longer blocks the preview: it is assigned automatically
        // after analysis, or left empty only when the taxonomy is unavailable.

        return $questions;
    }

    private function validateAndPreview(string $from, array $data): void
    {
        $data = $this->resolvePrices($data);

        if (!$this->hasMedia($data)) {
            $data['state'] = Conversation::STATE_COLLECTING;
            $data['pending_questions'] = [];
            $data['auto_analyze_at'] = 0;
            $this->conversation->save($from, $data);
            $this->sendText($from, Messages::t('analyze_requires_media'));

            return;
        }

        $questions = $this->validationQuestions($data);
        $priceQuestions = array_values(array_filter($questions, static fn (array $q): bool => in_array((string) ($q['field'] ?? ''), ['mrp', 'price', 'sale_price'], true)));
        $otherQuestions = array_values(array_filter($questions, static fn (array $q): bool => !in_array((string) ($q['field'] ?? ''), ['mrp', 'price', 'sale_price'], true)));

        // Price is asked before the retailer tag.
        if ($priceQuestions !== []) {
            $data['pending_questions'] = $priceQuestions;
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->conversation->save($from, $data);
            $this->sendClarifyQuestions($from, $data);

            return;
        }

        // The category is locked in at this point. Ask for the single retailer
        // tag before remaining missing-info questions.
        if (trim((string) ($data['retailer_tag'] ?? '')) === '' && empty($data['retailer_tag_skipped'])) {
            $data['pending_questions'] = [[
                'field' => 'retailer_tag',
                'kind' => 'tag',
                'key' => 'retailer_tag_prompt',
            ]];
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->conversation->save($from, $data);
            $this->sendButtons($from, Messages::t('retailer_tag_prompt'), [
                ['id' => 'SKIP_RETAILER_TAG', 'title' => Messages::t('btn_skip')],
            ]);

            return;
        }

        if ($otherQuestions !== []) {
            $data['pending_questions'] = $otherQuestions;
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->conversation->save($from, $data);
            $this->sendClarifyQuestions($from, $data);

            return;
        }

        $data['pending_questions'] = [];

        if ($this->ingestionEnabled) {
            $this->conversation->save($from, $data);
            $this->startIngestion($from, $data);

            return;
        }

        if ($this->cmsMode) {
            $this->conversation->save($from, $data);
            $this->handoffToCms($from, $data);

            return;
        }

        $this->conversation->save($from, $data);
        $this->buildPreview($from, $data);
    }

    private function sendClarifyQuestions(string $from, array $data): void
    {
        $lines = [Messages::t('clarify_intro')];
        $buttons = [];

        foreach ($data['pending_questions'] as $q) {
            if (($q['kind'] ?? '') === 'picker') {
                // The picker has its own message (and its own button).
                if (count($data['pending_questions']) === 1) {
                    $this->sendCategoryPicker($from, $data);

                    return;
                }
                $lines[] = Messages::t('missing_category');
                continue;
            }
            $lines[] = Messages::t($q['key'], $q['vars'] ?? []);
            if (($q['field'] ?? '') === 'retailer_tag') {
                $buttons[] = ['id' => 'SKIP_RETAILER_TAG', 'title' => Messages::t('btn_skip')];
            }
        }

        if ($buttons !== []) {
            $this->sendButtons($from, implode(PHP_EOL, $lines), array_slice($buttons, 0, 3));
            return;
        }
        $this->sendText($from, implode(PHP_EOL, $lines));
    }

    /**
     * Ask the operator to choose a category. The first level is a plain
     * numbered message of the curated parents: a number is the fastest reply
     * on a phone, and a native list cannot carry more than ten rows anyway.
     */
    private function sendCategoryPicker(string $from, array $data): void
    {
        $taxonomy = $this->safeTaxonomy();

        if ($taxonomy === null) {
            $this->sendText($from, Messages::t('category_api_failed'));

            return;
        }

        [$roots] = $this->categoryMenuLevel(['category_menu' => ['stack' => []]], $taxonomy);

        $lines = [Messages::t('category_pick_intro', ['count' => (string) $taxonomy->count()])];
        $suggested = (string) ($data['category_suggestion']['label'] ?? '');
        if ($suggested !== '') {
            $lines[] = Messages::t('category_suggested', ['label' => $suggested]);
        }
        $lines[] = '';

        foreach ($roots as $i => $root) {
            $lines[] = ($i + 1) . '. ' . (string) ($root['menu_label'] ?? $root['name']);
        }
        $lines[] = '';
        $lines[] = Messages::t('category_pick_hint', ['max' => (string) count($roots)]);

        $this->sendText($from, implode(PHP_EOL, $lines));
        $this->sendQuickAccess($from, $taxonomy);
    }

    /**
     * A second message for the leaves people ask for most: one letter each,
     * answered from any picker level. Kept separate from the numbered tree so
     * the two reply languages stay independent.
     */
    private function sendQuickAccess(string $from, Taxonomy $taxonomy): bool
    {
        $items = $this->quickAccess($taxonomy);
        if ($items === []) {
            return false;
        }

        $lines = [Messages::t('category_quick_intro')];
        foreach ($items as $item) {
            $lines[] = $item['letter'] . '. ' . $item['name'];
        }

        $this->sendText($from, implode(PHP_EOL, $lines));

        return true;
    }

    /**
     * Resolve the configured quick leaves against the live tree and give each
     * one a letter (A–M, so NONE and S keep their meanings). Duplicates and
     * anything that is already a numbered parent are dropped.
     *
     * @return array<int, array{letter: string, id: int, name: string}>
     */
    private function quickAccess(Taxonomy $taxonomy): array
    {
        $byName = [];
        foreach ($taxonomy->all() as $node) {
            $key = Taxonomy::normalize((string) $node['name']);
            $existing = $byName[$key] ?? null;
            if ($existing === null
                || ($taxonomy->children((int) $existing['id']) !== []
                    && $taxonomy->children((int) $node['id']) === [])) {
                $byName[$key] = $node;
            }
        }

        $parentIds = array_map(static fn (array $root): int => (int) $root['id'], $this->categoryParents($taxonomy));
        $seen = [];
        $out = [];
        $letter = 0;

        foreach (array_slice($this->categoryQuick, 0, self::CATEGORY_QUICK_MAX) as $name) {
            $node = $byName[Taxonomy::normalize($name)] ?? null;
            if ($node === null) {
                continue;
            }
            $id = (int) $node['id'];
            if (isset($seen[$id]) || in_array($id, $parentIds, true)) {
                continue;
            }
            $seen[$id] = true;
            $out[] = [
                'letter' => chr(65 + $letter),
                'id' => $id,
                'name' => (string) $node['name'],
            ];
            $letter++;
        }

        return $out;
    }

    /**
     * The children of the current drill-down level, plus the node we are
     * inside (null at the top level). The top level is the curated parent
     * list (in configured order) so the first message stays short; any other
     * top-level category can still be reached by typing its name.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>|null}
     */
    private function categoryMenuLevel(array $data, Taxonomy $taxonomy): array
    {
        $stack = array_values(array_filter(
            array_map('intval', (array) ($data['category_menu']['stack'] ?? [])),
            static fn (int $id): bool => $id > 0
        ));
        $parent = $stack === [] ? 0 : (int) end($stack);
        if ($parent === 0) {
            return [$this->categoryParents($taxonomy), null];
        }
        // Taxonomy::children(0) is empty by design: roots are their own list.
        $items = $taxonomy->children($parent);
        usort($items, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return [$items, $taxonomy->find($parent)];
    }

    /**
     * The configured parents that exist in the store, in configured order.
     * Falls back to every root when too few configured names match, so a
     * small or renamed taxonomy never produces a one-item menu.
     *
     * @return array<int, array<string, mixed>>
     */
    private function categoryParents(Taxonomy $taxonomy): array
    {
        $roots = $taxonomy->roots();
        $byName = [];
        foreach ($roots as $root) {
            $byName[strtolower((string) $root['name'])] = $root;
        }

        $picked = [];
        foreach ($this->categoryRoots as $label) {
            $key = strtolower(trim($label));
            if ($key === '') {
                continue;
            }
            $node = $byName[$key] ?? $byName[$key . 's'] ?? null;
            if ($node === null) {
                continue;
            }
            $picked[(int) $node['id']] = ['menu_label' => $label] + $node;
        }

        if (count($picked) >= 2) {
            return array_values($picked);
        }

        usort($roots, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return $roots;
    }

    /**
     * Continue the picker at the current level: the parent list when nothing
     * is drilled into yet, otherwise a native list of the node's children.
     */
    private function sendCategoryMenu(string $from, array $data): void
    {
        $taxonomy = $this->safeTaxonomy();
        if ($taxonomy === null) {
            $this->sendCategoryPicker($from, $data);

            return;
        }

        $stack = array_values(array_filter(
            array_map('intval', (array) ($data['category_menu']['stack'] ?? [])),
            static fn (int $id): bool => $id > 0
        ));
        if ($stack === []) {
            $this->sendCategoryPicker($from, $data);

            return;
        }

        $this->sendCategoryPage($from, $data, (int) end($stack), 0);
    }

    /**
     * One page of a category's children as a native WhatsApp list. Eight
     * children plus a "use this category" row and one navigation row fills
     * the ten-row limit; on the last page the nav row is "Back".
     */
    private function sendCategoryPage(string $from, array $data, int $parentId, int $page): void
    {
        $taxonomy = $this->safeTaxonomy();
        $parent = $taxonomy?->find($parentId);
        if ($taxonomy === null || $parent === null) {
            $this->sendCategoryPicker($from, $data);

            return;
        }

        $children = $taxonomy->children($parentId);
        usort($children, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        $total = count($children);
        // Ten rows is the WhatsApp ceiling: one "use this" row, the children
        // and up to two navigation rows. Seven children leave room for both
        // Previous and Next on the middle pages; a level that fits on one page
        // keeps all eight.
        $size = $total <= self::CATEGORY_PAGE_SIZE ? self::CATEGORY_PAGE_SIZE : self::CATEGORY_PAGE_SIZE - 1;
        $pages = max(1, (int) ceil($total / $size));
        $page = max(0, min($page, $pages - 1));
        $slice = array_slice($children, $page * $size, $size);

        $label = (string) $parent['name'];
        $rows = [[
            'id' => 'wa_cat_pick:' . $parentId,
            'title' => mb_substr(Messages::t('category_list_use', ['label' => $label]), 0, 24),
        ]];
        foreach ($slice as $child) {
            $rows[] = [
                'id' => 'wa_cat:' . (int) $child['id'],
                'title' => mb_substr((string) $child['name'], 0, 24),
            ];
        }
        if ($page > 0) {
            $rows[] = [
                'id' => 'wa_cat_more:' . $parentId . ':' . ($page - 1),
                'title' => Messages::t('category_list_prev'),
            ];
        }
        if ($page + 1 < $pages) {
            $rows[] = [
                'id' => 'wa_cat_more:' . $parentId . ':' . ($page + 1),
                'title' => Messages::t('category_list_more'),
            ];
        } else {
            $rows[] = ['id' => 'wa_cat_back', 'title' => Messages::t('category_list_back')];
        }

        $body = Messages::t('category_list_body', [
            'parent' => (string) $parent['name'],
            'count' => (string) $total,
            'page' => (string) ($page + 1),
            'pages' => (string) $pages,
        ]);

        try {
            $this->whatsapp->sendList($from, $body, Messages::t('category_list_button'), $rows, mb_substr((string) $parent['name'], 0, 24));

            return;
        } catch (\Throwable $e) {
            // The list is the fast path; a text drill-down still works if the
            // interactive message is rejected.
            $this->log->warn('category_list_failed', [
                'corr' => Logger::correlationId($from),
                'error' => $e->getMessage(),
            ]);
        }

        $this->sendCategoryTextMenu($from, $data, $taxonomy);
    }

    /**
     * Plain-text representation of the current level, used when the native
     * list cannot be delivered. Numbers walk the tree exactly as before.
     */
    private function sendCategoryTextMenu(string $from, array $data, Taxonomy $taxonomy): void
    {
        [$items, $current] = $this->categoryMenuLevel($data, $taxonomy);
        $lines = [];
        if ($current !== null) {
            $lines[] = Messages::t('category_menu_here', ['label' => (string) $current['label']]);
        }
        foreach ($items as $i => $item) {
            $lines[] = ($i + 1) . '. ' . (string) ($item['menu_label'] ?? $item['name']);
        }
        $lines[] = Messages::t('category_menu_controls');
        if ($current !== null) {
            $lines[] = Messages::t('category_menu_select', ['label' => (string) $current['name']]);
        }

        $this->sendText($from, implode(PHP_EOL, $lines));
    }

    /**
     * Handle a tap inside a native category list.
     */
    private function onCategoryListReply(string $from, array $data, string $id): void
    {
        if (($data['state'] ?? '') !== Conversation::STATE_CLARIFYING) {
            $this->sendText($from, Messages::t('stale_action'));

            return;
        }

        $taxonomy = $this->safeTaxonomy();
        if ($taxonomy === null) {
            $this->sendCategoryPicker($from, $data);

            return;
        }

        $stack = array_values(array_filter(
            array_map('intval', (array) ($data['category_menu']['stack'] ?? [])),
            static fn (int $id): bool => $id > 0
        ));

        if ($id === 'wa_cat_back') {
            array_pop($stack);
            $data['category_menu'] = ['stack' => $stack];
            $this->conversation->save($from, $data);
            $this->sendCategoryMenu($from, $data);

            return;
        }

        if (str_starts_with($id, 'wa_cat_pick:')) {
            $parent = (int) substr($id, strlen('wa_cat_pick:'));
            if ($parent <= 0 || (int) end($stack) !== $parent) {
                $this->sendCategoryMenu($from, $data);

                return;
            }
            $this->applyCategoryPick($from, $parent, 'list');

            return;
        }

        if (str_starts_with($id, 'wa_cat_more:')) {
            $parts = explode(':', $id);
            $parent = (int) ($parts[1] ?? 0);
            $page = max(0, (int) ($parts[2] ?? 0));
            if ($parent <= 0 || (int) end($stack) !== $parent) {
                $this->sendCategoryMenu($from, $data);

                return;
            }
            $this->sendCategoryPage($from, $data, $parent, $page);

            return;
        }

        $categoryId = (int) substr($id, strlen('wa_cat:'));
        if ($categoryId <= 0) {
            $this->sendCategoryMenu($from, $data);

            return;
        }

        $node = $taxonomy->find($categoryId);
        if ($node === null || !$this->categoryIsInLevel($node, $stack, $taxonomy)) {
            $this->sendCategoryMenu($from, $data);

            return;
        }

        if ($taxonomy->children($categoryId) !== []) {
            $stack[] = $categoryId;
            $data['category_menu'] = ['stack' => $stack];
            $this->conversation->save($from, $data);
            $this->sendCategoryPage($from, $data, $categoryId, 0);

            return;
        }

        $this->applyCategoryPick($from, $categoryId, 'list');
    }

    /**
     * A tapped row must belong to the level it was rendered for: a stale list
     * from before a "Back" must not attach a category from another branch.
     *
     * @param array<string, mixed> $node
     * @param array<int, int> $stack
     */
    private function categoryIsInLevel(array $node, array $stack, Taxonomy $taxonomy): bool
    {
        $parent = $stack === [] ? 0 : (int) end($stack);
        if ((int) ($node['parent'] ?? 0) !== $parent) {
            return false;
        }
        if ($parent === 0) {
            $ids = array_map(static fn (array $root): int => (int) $root['id'], $this->categoryParents($taxonomy));

            return in_array((int) $node['id'], $ids, true);
        }

        return true;
    }

    /**
     * Apply a category chosen outside the number flow (hosted page or a
     * native list tap). Returns the outcome so the caller can show it; null
     * id means "no category".
     *
     * @return array{ok: bool, reason: string, label: string}
     */
    public function applyCategoryPick(string $from, ?int $categoryId, string $surface = 'web'): array
    {
        $data = $this->conversation->get($from);
        $state = (string) ($data['state'] ?? Conversation::STATE_IDLE);
        if (!in_array($state, [Conversation::STATE_CLARIFYING, Conversation::STATE_PREVIEW_READY], true)) {
            return ['ok' => false, 'reason' => 'stale', 'label' => ''];
        }

        $this->currentFrom = $from;

        $label = '';
        if ($categoryId === null || $categoryId <= 0) {
            $data['category'] = [
                'id' => null,
                'name' => '',
                'label' => '',
                'path' => [],
                'confidence' => 0.0,
                'skipped' => true,
                'source' => 'user',
            ];
            $data['category_menu'] = null;
        } else {
            $node = $this->safeTaxonomy()?->find($categoryId);
            if ($node === null) {
                return ['ok' => false, 'reason' => 'unknown_category', 'label' => ''];
            }
            $data = $this->assignCategoryNode($data, $node);
            $label = (string) $node['label'];
        }

        $data['pending_questions'] = [];
        $data['category_menu'] = null;
        $this->conversation->save($from, $data);
        $this->log->info('category_picked', [
            'corr' => Logger::correlationId($from),
            'category_id' => $categoryId,
            'label' => $label,
            'surface' => $surface,
        ]);
        $this->validateAndPreview($from, $data);

        return ['ok' => true, 'reason' => 'applied', 'label' => $label];
    }

    /** @param array<string, mixed> $node */
    private function assignCategoryNode(array $data, array $node): array
    {
        $data['category'] = $this->categoryRow(['confidence' => 1.0] + $node, 'operator');
        $data['fields']['category'] = (string) $node['label'];
        $data['analysis']['category'] = (string) $node['name'];
        $data['analysis']['category_path'] = (string) $node['label'];
        $data['category_menu'] = null;

        return $data;
    }

    private function safeTaxonomy(): ?Taxonomy
    {
        try {
            return $this->categoryService->taxonomy();
        } catch (\Throwable $e) {
            $this->log->warn('category_fetch_failed', [
                'corr' => $this->currentFrom === null ? '-' : Logger::correlationId($this->currentFrom),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }


    private function onClarifyAnswer(string $from, array $data, string $text): void
    {
        $questions = $data['pending_questions'] ?? [];

        if ($questions === []) {
            $this->validateAndPreview($from, $data);

            return;
        }

        $upper = mb_strtoupper(trim($text), 'UTF-8');
        if (in_array($upper, self::ANALYZE_COMMANDS, true)) {
            $this->sendClarifyQuestions($from, $data);

            return;
        }

        $q = $questions[0];
        $field = (string) $q['field'];

        if ($field === 'mrp' || $field === 'price') {
            $parsed = PriceNormalizer::parse($text, true);
            if ($parsed === null) {
                $questions[0]['key'] = 'price_invalid';
                $questions[0]['vars'] = ['raw' => mb_substr(trim($text), 0, 40)];
                $data['pending_questions'] = $questions;
                $this->conversation->save($from, $data);
                $this->sendText($from, Messages::t('price_invalid', ['raw' => mb_substr(trim($text), 0, 40)]));

                return;
            }
            $data['fields']['mrp'] = $parsed['amount'];
            $data['fields']['price'] = $parsed['amount'];
            if ($parsed['currency'] !== '') {
                $data['fields']['currency'] = $parsed['currency'];
                $data['currency'] = $parsed['currency'];
            }
            if (!empty($data['analysis'])) {
                $data['analysis']['mrp'] = $parsed['amount'];
                $data['analysis']['price'] = $parsed['amount'];
                $data['analysis']['missing_info'] = array_values(array_diff($data['analysis']['missing_info'] ?? [], ['price', 'mrp']));
            }
            if ($this->marginEnabled($from)) {
                $data = $this->resolvePrices($data);
                $questions = array_values(array_filter($questions, static fn (array $q): bool => ($q['field'] ?? '') !== 'margin'));
            }
        } elseif ($field === 'sale_price') {
            $parsed = PriceNormalizer::parse($text, true);
            $mrp = (string) ($data['fields']['mrp'] ?? $data['fields']['price'] ?? '');
            if ($parsed === null || ($mrp !== '' && (float) $parsed['amount'] >= (float) $mrp)) {
                $questions[0]['key'] = $parsed === null ? 'sale_invalid' : 'sale_not_below_mrp';
                $questions[0]['vars'] = ['raw' => mb_substr(trim($text), 0, 40)];
                $data['pending_questions'] = $questions;
                $this->conversation->save($from, $data);
                $this->sendText($from, Messages::t($questions[0]['key'], $questions[0]['vars']));

                return;
            }
            $data['fields']['sale_price'] = $parsed['amount'];
        } elseif ($field === 'margin') {
            $margin = MarginCalculator::parseMargin($text);
            if ($margin === null || $margin <= 0) {
                $questions[0]['key'] = 'margin_invalid';
                $questions[0]['vars'] = ['raw' => mb_substr(trim($text), 0, 40)];
                $data['pending_questions'] = $questions;
                $this->conversation->save($from, $data);
                $this->sendText($from, Messages::t('margin_invalid', $questions[0]['vars']));

                return;
            }
            $data['fields']['margin'] = (string) $margin;
            $data['margin'] = $margin;
            $data['margin_source'] = 'manual';
            $data = $this->resolvePrices($data);
        } elseif ($field === 'category') {
            $kind = (string) ($q['kind'] ?? '');

            // A single letter answered while the picker is open is the
            // quick-access shortcut (A–M). Letters that are not offered fall
            // through to the normal typed-name resolver below.
            if ($kind === 'picker' && preg_match('/^[A-Za-z]$/', trim($text)) === 1) {
                $taxonomy = $this->safeTaxonomy();
                if ($taxonomy !== null) {
                    $letter = strtoupper(trim($text));
                    foreach ($this->quickAccess($taxonomy) as $item) {
                        if ($item['letter'] === $letter) {
                            $this->applyCategoryPick($from, $item['id'], 'quick');

                            return;
                        }
                    }
                }
            }

            if ($upper === 'NONE' || $upper === 'SKIP') {
                $data['category'] = ['id' => null, 'name' => '', 'label' => '', 'path' => [], 'confidence' => 0.0, 'skipped' => true, 'source' => 'user'];
                $data['category_menu'] = null;
            } elseif ($kind === 'picker' && $upper === 'QUICK') {
                $taxonomy = $this->safeTaxonomy();
                if ($taxonomy === null) {
                    $this->sendCategoryPicker($from, $data);

                    return;
                }
                if (!$this->sendQuickAccess($from, $taxonomy)) {
                    $this->sendCategoryPicker($from, $data);
                }

                return;
            } elseif ($kind === 'picker' && in_array($upper, ['PICK', 'LINK', 'CATEGORY'], true)) {
                $this->sendCategoryPicker($from, $data);

                return;
            } elseif ($kind === 'picker' && ctype_digit(trim($text))) {
                // Drill-down: numbers walk the real tree, one level at a time.
                $taxonomy = $this->safeTaxonomy();
                if ($taxonomy === null) {
                    $this->sendCategoryPicker($from, $data);

                    return;
                }

                $stack = array_values(array_filter(
                    array_map('intval', (array) ($data['category_menu']['stack'] ?? [])),
                    static fn (int $id): bool => $id > 0
                ));
                $n = (int) trim($text);

                if ($n === 0) {
                    array_pop($stack);
                    $data['category_menu'] = ['stack' => $stack];
                    $this->conversation->save($from, $data);
                    $this->sendCategoryMenu($from, $data);

                    return;
                }

                [$items] = $this->categoryMenuLevel($data, $taxonomy);
                $pick = $items[$n - 1] ?? null;
                if ($pick === null) {
                    $this->sendCategoryMenu($from, $data);

                    return;
                }

                if ($taxonomy->children((int) $pick['id']) !== []) {
                    $stack[] = (int) $pick['id'];
                    $data['category_menu'] = ['stack' => $stack];
                    $this->conversation->save($from, $data);
                    $this->sendCategoryMenu($from, $data);

                    return;
                }

                $data = $this->assignCategoryNode($data, $pick);
            } elseif ($kind === 'picker' && $upper === 'S') {
                // "S" selects the branch itself rather than descending further.
                $taxonomy = $this->safeTaxonomy();
                [, $current] = $taxonomy === null ? [[], null] : $this->categoryMenuLevel($data, $taxonomy);
                if ($current === null) {
                    $this->sendCategoryMenu($from, $data);

                    return;
                }
                $data = $this->assignCategoryNode($data, $current);
            } else {
                // Typed category: resolve against the real store taxonomy.
                $typed = trim($text);
                $data['fields']['category'] = $typed;
                $audience = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);
                $resolved = $this->categoryService->resolveTyped($typed, $audience);
                if ($resolved !== null && $resolved['confidence'] >= 0.55) {
                    $data['category'] = $this->categoryRow($resolved, 'typed');
                } else {
                    // Keep the name, but never attach a guessed id.
                    $data['category'] = [
                        'id' => null,
                        'name' => $typed,
                        'label' => $typed,
                        'path' => [],
                        'confidence' => (float) ($resolved['confidence'] ?? 0.0),
                        'source' => 'typed',
                        'skipped' => false,
                    ];
                    if ($resolved === null) {
                        $this->sendText($from, Messages::t('category_not_found_hint', ['name' => $typed]));
                    }
                }
            }
        } elseif (in_array($field, ['title', 'description', 'short_description'], true)) {
            $value = trim($text);
            if ($field === 'description') {
                $clean = DescriptionSanitizer::sanitize($value);
                $value = $clean['text'];
                if ($clean['issues'] !== []) {
                    $this->sendText($from, Messages::t('description_cleaned'));
                }
            }
            $data['fields'][$field] = $value;
            if (!empty($data['analysis'])) {
                $data['analysis'][$field] = $value;
                $data['analysis']['generated_fields'] = array_values(
                    array_diff($data['analysis']['generated_fields'] ?? [], [$field])
                );
                $data['analysis']['missing_info'] = array_values(
                    array_diff($data['analysis']['missing_info'] ?? [], [$field])
                );
            }
        } elseif ($field === 'retailer_tag') {
            $value = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($value === '' || in_array($upper, ['SKIP', 'NONE', 'NO', '-'], true)) {
                $data['retailer_tag'] = '';
                $data['retailer_tag_skipped'] = true;
            } else {
                $data['retailer_tag'] = mb_substr($value, 0, 80);
                $data['retailer_tag_skipped'] = false;
            }
        } elseif ($field === 'audience') {
            $data['audience'] = [
                'value' => Audience::normalize($text),
                'source' => 'user',
                'confidence' => 1.0,
            ];
        }

        array_shift($questions);
        $data['pending_questions'] = $questions;
        $this->conversation->save($from, $data);

        if ($questions !== []) {
            $this->sendClarifyQuestions($from, $data);

            return;
        }

        // All questions resolved → final category check then preview.
        if (($data['category']['id'] ?? null) === null && empty($data['category']['skipped'])
            && trim((string) ($data['category']['name'] ?? '')) === '') {
            $data['category_menu'] = ['stack' => []];
            $data['pending_questions'] = [[
                'field' => 'category',
                'kind' => 'picker',
                'key' => 'missing_category',
                'vars' => ['ai' => '-'],
            ]];
            $data['state'] = Conversation::STATE_CLARIFYING;
            $this->conversation->save($from, $data);
            $this->sendCategoryPicker($from, $data);

            return;
        }

        $this->validateAndPreview($from, $data);
    }

    // ---------------------------------------------------------------- editing

    private function onEditingText(string $from, array $data, string $text, string $upper): void
    {

        if (in_array($upper, self::DONE_COMMANDS, true)) {
            if ((int) ($data['analyzed_seq'] ?? -1) !== (int) ($data['collect_seq'] ?? 0)) {
                // New free text arrived since the last analysis → re-analyse with it.
                $data['state'] = Conversation::STATE_COLLECTING;
                $data['auto_analyze_at'] = time();
                $this->conversation->save($from, $data);
                $this->runAnalysis($from, true);

                return;
            }
            $data['state'] = Conversation::STATE_COLLECTING;
            $this->conversation->save($from, $data);
            $this->resolveCategoryThenValidate($from, $data);

            return;
        }

        if (preg_match('/^FEATURE\s+(\d+)$/i', $text, $m)) {
            $n = (int) $m[1];
            if ($n >= 1 && $n <= count($data['images'])) {
                $img = array_splice($data['images'], $n - 1, 1);
                array_unshift($data['images'], $img[0]);
                $this->conversation->save($from, $data);
                $this->sendText($from, Messages::t('feature_set', ['n' => $n]));

                return;
            }
        }

        $before = $data['fields'];
        $data = $this->absorbText($data, $text);
        $labeled = json_encode($before) !== json_encode($data['fields']);

        if (isset($data['audience']) && ($data['audience']['source'] ?? '') === 'user') {
            // Audience was corrected inline; reflect it in the analysis.
            if (!empty($data['analysis'])) {
                $data['analysis']['audience'] = $data['audience']['value'];
            }
        }

        if (!$labeled) {
            // Unlabelled text: kept and folded into the next analysis on DONE.
            $data['text_lines'][] = $text;
            $data['collect_seq'] = (int) ($data['collect_seq'] ?? 0) + 1;
            $this->conversation->save($from, $data);
            $this->sendText($from, Messages::t('edit_received'));

            return;
        }

        // Labeled corrections applied directly; stay in EDITING until DONE.
        $data['collect_seq'] = (int) ($data['collect_seq'] ?? 0) + 1;
        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t('edit_received'));
    }

    // ------------------------------------------------------------------- CMS

    private function handoffToCms(string $from, array $data): void
    {
        unset($data['cms_error']);
        if ($this->cms === null) {
            $this->cmsFail($from, $data, 'CMS not configured');

            return;
        }

        $data['state'] = Conversation::STATE_CREATING;
        $data['last_action'] = 'cms_handoff';
        $data['creating_at'] = time();
        $this->conversation->save($from, $data);
        $this->log->info('cms_handoff_started', ['corr' => Logger::correlationId($from)]);

        $ref = strtoupper(substr((string) ($data['submission_id'] ?? bin2hex(random_bytes(8))), 0, 8));
        $payload = $this->cmsIntakePayload($from, $data);
        $payload['ref'] = $ref;

        $result = $this->cms->intake($payload);
        if (($result['ok'] ?? false) !== true) {
            $this->cmsFail($from, $data, (string) ($result['error'] ?? 'unknown CMS error'));

            return;
        }

        $entries = [];
        foreach ((array) ($data['images'] ?? []) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $entries[] = [
                'type' => 'image',
                'name' => (string) ($image['name'] ?? 'image.jpg'),
                'mime' => (string) ($image['mime'] ?? 'image/jpeg'),
                'base64' => (string) ($image['base64'] ?? ''),
            ];
        }
        foreach ($this->videoUploadEntries($data) as $video) {
            $entries[] = [
                'type' => 'video',
                'name' => (string) ($video['name'] ?? 'video.mp4'),
                'mime' => (string) ($video['mime'] ?? 'video/mp4'),
                'base64' => (string) ($video['base64'] ?? ''),
            ];
        }
        $thumbs = [];
        foreach ((array) ($data['video_frames'] ?? []) as $frame) {
            if (!is_array($frame)) {
                continue;
            }
            $videoId = (string) ($frame['video_id'] ?? '');
            $frameBase64 = (string) ($frame['base64'] ?? '');
            if ($videoId === '' || $frameBase64 === '' || isset($thumbs[$videoId])) {
                continue;
            }
            $thumbs[$videoId] = [
                'type' => 'video_thumb',
                'name' => 'thumb-' . $videoId . '.jpg',
                'mime' => (string) ($frame['mime'] ?? 'image/jpeg'),
                'base64' => $frameBase64,
            ];
        }
        foreach ($thumbs as $thumb) {
            $entries[] = $thumb;
        }

        $done = (array) ($data['cms_media_done'] ?? []);
        foreach ($entries as $entry) {
            $key = hash('sha256', $entry['type'] . "\0" . $entry['name'] . "\0" . $entry['base64']);
            if (isset($done[$key])) {
                continue;
            }
            $media = $this->cms->media($ref, $entry);
            if (($media['ok'] ?? false) !== true) {
                $data['cms_media_done'] = $done;
                $this->cmsFail($from, $data, (string) ($media['error'] ?? $entry['type'] . ' upload failed'));

                return;
            }
            $done[$key] = time();
            $data['cms_media_done'] = $done;
            $this->conversation->save($from, $data);
        }

        $finalize = $this->cms->finalize($ref);
        $status = strtoupper((string) ($finalize['status'] ?? ''));
        if (($finalize['ok'] ?? false) !== true && !self::cmsFinalizeTerminal($finalize)) {
            $data['cms_media_done'] = $done;
            $this->cmsFail($from, $data, (string) ($finalize['error'] ?? 'CMS finalize failed'));

            return;
        }

        $published = ($finalize['published'] ?? false) === true;
        $reason = mb_substr((string) ($finalize['error'] ?? 'publish failed'), 0, 160);
        $this->log->info('cms_finalize_complete', [
            'corr' => Logger::correlationId($from),
            'ref' => $ref,
            'status' => $status,
            'published' => $published,
        ]);

        $this->deleteMediaFiles($data);
        $this->conversation->reset($from);
        $this->log->info('cms_handoff_complete', [
            'corr' => Logger::correlationId($from),
            'ref' => $ref,
        ]);
        if ($published) {
            $this->sendText($from, Messages::t('cms_published', [
                'ref' => $ref,
                'product_id' => (string) ((int) ($finalize['product_id'] ?? 0)),
            ]));
        } elseif ($status === 'FAILED' || $status === 'CANCELLED') {
            $this->sendText($from, Messages::t('cms_publish_failed', [
                'ref' => $ref,
                'reason' => $reason,
            ]));
        } else {
            $this->sendText($from, Messages::t('cms_saved', ['ref' => $ref]));
        }
    }

    /** @param array<string, mixed> $result */
    private static function cmsFinalizeTerminal(array $result): bool
    {
        return in_array(
            strtoupper((string) ($result['status'] ?? '')),
            ['PUBLISHED', 'FAILED', 'CANCELLED', 'NEW'],
            true
        );
    }

    private function cmsFail(string $from, array $data, string $reason): void
    {
        $data['state'] = Conversation::STATE_PREVIEW_READY;
        $data['last_action'] = 'cms_handoff';
        $data['creating_at'] = 0;
        $data['cms_error'] = mb_substr($reason, 0, 300);
        $this->conversation->save($from, $data);
        $this->log->error('cms_handoff_failed', [
            'corr' => Logger::correlationId($from),
            'error' => $reason,
        ]);
        $this->sendText($from, Messages::t('cms_failed', ['reason' => mb_substr($reason, 0, 160)]));
        $this->sendCmsFailureActions($from, $data);
    }

    /** @param array<string, mixed> $data */
    private function cmsIntakePayload(string $from, array $data): array
    {
        $analysis = $data['analysis'] ?? [];
        $fields = $data['fields'];
        $mrp = trim((string) ($fields['mrp'] ?? $fields['price'] ?? $analysis['mrp'] ?? ''));
        $sale = trim((string) ($fields['sale_price'] ?? $analysis['sale_price'] ?? ''));
        $margin = trim((string) ($fields['margin'] ?? $data['margin'] ?? ''));
        $category = $data['category'] ?? [];
        $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : [];
        $woo = is_array($ingestion['woo'] ?? null) ? $ingestion['woo'] : [];
        if ($woo === [] && is_array($data['draft_product'] ?? null)) {
            $woo = $data['draft_product'];
        }
        $submissionId = (string) ($data['submission_id'] ?? '');
        $ref = (string) ($ingestion['ref'] ?? '');
        if ($ref === '' && $submissionId !== '') {
            $ref = strtoupper(substr($submissionId, 0, 8));
        }
        $wooId = (int) ($woo['id'] ?? 0);
        $explicitMrp = trim((string) ($data['mrp_before_margin'] ?? ''));
        $base = trim((string) ($data['base_price'] ?? $fields['base_price'] ?? $explicitMrp));
        if ($base === '') {
            $base = $mrp !== '' ? $mrp : $sale;
        }
        $fetchSource = trim((string) ($data['mrp_fetch_source'] ?? $data['mrp_source_before_margin'] ?? ''));
        $mrpOverridden = in_array('derived_mrp_differs_from_explicit', (array) ($data['price_issues'] ?? []), true)
            || ($fetchSource !== '' && $fetchSource !== 'none' && $fetchSource !== 'generic_mrp' && $explicitMrp !== ''
                && $base !== '' && (float) $explicitMrp !== (float) $base);

        return [
            'sender' => $from,
            'status' => 'PROCESSING',
            'title' => (string) ($fields['title'] ?? $analysis['title'] ?? ''),
            'description' => (string) ($fields['description'] ?? $analysis['description'] ?? ''),
            'short_description' => (string) ($fields['short_description'] ?? $analysis['short_description'] ?? ''),
            'ai_tags' => array_values(array_filter(array_map(
                static fn ($tag): string => trim((string) $tag),
                (array) ($analysis['tags'] ?? [])
            ), static fn (string $tag): bool => $tag !== '')),
            'retailer_tag' => trim((string) ($data['retailer_tag'] ?? '')),
            'category_id' => (int) ($category['id'] ?? 0),
            'category_label' => (string) ($category['label'] ?? $category['name'] ?? ''),
            'audience' => (string) ($data['audience']['value'] ?? Audience::UNKNOWN),
            'base_price' => $base,
            'mrp' => $mrp,
            'sale_price' => $sale,
            'margin' => $margin,
            'raw_text' => (string) ($data['raw_text'] ?? ''),
            'analysis' => $analysis,
            'submission_id' => $submissionId,
            'ref' => $ref,
            'woo_draft_id' => $wooId,
            'woo_product_id' => $wooId,
            'woo_permalink' => (string) ($woo['permalink'] ?? ''),
            'woo_status' => (string) ($woo['status'] ?? ''),
            'margin_source' => (string) ($data['margin_source'] ?? ''),
            'mrp_overridden' => $mrpOverridden ? 1 : 0,
        ];
    }

    private function startIngestion(string $from, array $data): void
    {
        $submissionId = trim((string) ($data['submission_id'] ?? ''));
        if ($submissionId === '') {
            $submissionId = bin2hex(random_bytes(8));
            $data['submission_id'] = $submissionId;
        }

        $data['ingestion'] = [
            'submission_id' => $submissionId,
            'ref' => strtoupper(substr($submissionId, 0, 8)),
            'woo' => null,
            'intake_done' => false,
            'media_done' => [],
            'finalize_done' => false,
            'published' => false,
            'publish_status' => '',
            'publish_error' => '',
            'publish_product_id' => 0,
            'publish_permalink' => '',
            'receipt_sent' => false,
            'failure_notified' => false,
            'failure_count' => 0,
            'first_error_at' => 0,
            'next_at' => 0,
            'last_error' => '',
        ];
        $data['state'] = Conversation::STATE_INGESTING;
        $data['last_action'] = 'ingestion';
        $data['creating_at'] = time();
        $data['pending_questions'] = [];
        $data['auto_analyze_at'] = 0;
        $this->conversation->save($from, $data);

        $this->sendText($from, Messages::t('ingestion_queued'));

        // Persist a self-contained job and free the sender at once.
        $this->enqueueIngestionJob($from, $data);
        // Only drain inline when async worker mode is disabled (dev/tests/legacy).
        if (!$this->ingestionAsync) {
            $this->drainJobs();
        }
    }

    /**
     * Snapshot everything the worker needs into a job record, then reset the
     * conversation to a fresh collection so the same number can submit again
     * immediately. The staged clip files stay on disk until the job finishes.
     */
    private function enqueueIngestionJob(string $from, array $data): void
    {
        $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : [];
        $submissionId = trim((string) ($ingestion['submission_id'] ?? $data['submission_id'] ?? ''));
        if ($submissionId === '') {
            $submissionId = bin2hex(random_bytes(8));
        }
        $ref = (string) ($ingestion['ref'] ?? strtoupper(substr($submissionId, 0, 8)));
        $ingestion['submission_id'] = $submissionId;
        $ingestion['ref'] = $ref;
        $ingestion['next_at'] = 0;
        $ingestion['failure_count'] = 0;
        $ingestion['first_error_at'] = 0;
        $ingestion['failure_notified'] = false;
        $data['ingestion'] = $ingestion;

        $this->store->set('job:' . $ref, [
            '__job' => true,
            'kind' => 'ingest',
            'from' => $from,
            'ref' => $ref,
            'submission_id' => $submissionId,
            'created_at' => time(),
            'updated_at' => time(),
            'next_at' => 0,
            'attempts' => 0,
            'data' => $data,
        ]);
        $this->log->info('ingestion_enqueued', [
            'corr' => Logger::correlationId($from),
            'ref' => $ref,
        ]);

        $pendingMedia = $data['pending_media'] ?? [];
        $this->conversation->reset($from);
        $fresh = $this->conversation->fresh();
        $fresh['state'] = Conversation::STATE_COLLECTING;
        $fresh['submission_id'] = bin2hex(random_bytes(8));
        $fresh['epoch'] = substr($fresh['submission_id'], 0, 6);
        $fresh['created_at'] = time();
        if ($pendingMedia !== []) {
            $fresh['pending_media'] = $pendingMedia;
        }
        $this->conversation->save($from, $fresh);

    }

    private function drainIngestion(): int
    {
        if (!$this->ingestionEnabled) {
            return 0;
        }

        $processed = 0;
        foreach ($this->store->allSessions() as $session) {
            if (($session['state'] ?? '') !== Conversation::STATE_INGESTING) {
                continue;
            }
            $from = (string) ($session['from'] ?? '');
            if ($from !== '' && $this->processIngestion($from)) {
                $processed++;
            }
        }

        return $processed;
    }

    private function processIngestion(string $from): bool
    {
        if (!$this->ingestionEnabled) {
            return false;
        }

        $data = $this->conversation->get($from);
        if (($data['state'] ?? '') !== Conversation::STATE_INGESTING) {
            return false;
        }
        $ingestion = $data['ingestion'] ?? null;
        if (!is_array($ingestion)) {
            return false;
        }
        $submissionId = trim((string) ($ingestion['submission_id'] ?? ($data['submission_id'] ?? '')));
        if ($submissionId === '' || (int) ($ingestion['next_at'] ?? 0) > time()) {
            return false;
        }

        $claim = 'ingest:' . $submissionId;
        if (!$this->store->claim($claim, 300)) {
            return false;
        }

        try {
            $data = $this->conversation->get($from);
            if (($data['state'] ?? '') !== Conversation::STATE_INGESTING) {
                return false;
            }
            $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : [];
            $this->currentFrom = $from;
            $ref = (string) ($ingestion['ref'] ?? strtoupper(substr($submissionId, 0, 8)));

            $data = $this->runIngestionSteps($from, $data, $ingestion, function (array $d) use ($from): void {
                $this->saveIngestionCheckpoint($from, $d['ingestion']);
            });
            $ingestion = $data['ingestion'];

            if (empty($ingestion['receipt_sent'])) {
                $published = !empty($ingestion['published']);
                $publishStatus = strtoupper((string) ($ingestion['publish_status'] ?? ''));
                if ($published) {
                    $key = 'ingestion_published';
                    $vars = [
                        'ref' => $ref,
                        'product_id' => (string) ((int) ($ingestion['publish_product_id'] ?? 0)),
                    ];
                } elseif ($publishStatus === 'FAILED' || $publishStatus === 'CANCELLED') {
                    $key = 'ingestion_publish_failed';
                    $vars = [
                        'ref' => $ref,
                        'woo_id' => (string) ((int) ($ingestion['woo']['id'] ?? 0)),
                        'reason' => mb_substr((string) ($ingestion['publish_error'] ?? 'publish failed'), 0, 160),
                    ];
                } else {
                    $key = empty($ingestion['failure_notified']) ? 'ingestion_success' : 'ingestion_recovered';
                    $vars = [
                        'ref' => $ref,
                        'woo_id' => (string) ((int) ($ingestion['woo']['id'] ?? 0)),
                    ];
                }
                $this->sendText($from, Messages::t($key, $vars));
                $ingestion['receipt_sent'] = true;
                $this->saveIngestionCheckpoint($from, $ingestion);
            }

            $data = $this->conversation->get($from);
            $pendingMedia = $data['pending_media'] ?? [];
            $this->deleteMediaFiles($data);
            $this->conversation->reset($from);
            $fresh = $this->conversation->fresh();
            $fresh['state'] = Conversation::STATE_COLLECTING;
            $fresh['submission_id'] = bin2hex(random_bytes(8));
            $fresh['epoch'] = substr($fresh['submission_id'], 0, 6);
            $fresh['created_at'] = time();
            if ($pendingMedia !== []) {
                $fresh['pending_media'] = $pendingMedia;
            }
            $this->conversation->save($from, $fresh);

            $this->log->info('ingestion_complete', [
                'corr' => Logger::correlationId($from),
                'ref' => $ref,
                'submission_id' => $submissionId,
            ]);

            return true;
        } catch (\Throwable $e) {
            $reason = $this->trimReason($e->getMessage());
            $this->log->error('ingestion_failed', [
                'corr' => Logger::correlationId($from),
                'submission_id' => $submissionId,
                'error' => $reason,
            ]);
            $fresh = $this->conversation->get($from);
            if (($fresh['state'] ?? '') !== Conversation::STATE_INGESTING) {
                return false;
            }
            $checkpoint = is_array($fresh['ingestion'] ?? null) ? $fresh['ingestion'] : [];
            $failures = (int) ($checkpoint['failure_count'] ?? 0) + 1;
            $firstErrorAt = (int) ($checkpoint['first_error_at'] ?? 0);
            if ($firstErrorAt <= 0) {
                $firstErrorAt = time();
            }
            $notify = empty($checkpoint['failure_notified'])
                && (time() - $firstErrorAt) >= self::INGESTION_NOTIFY_AFTER_SECONDS;
            $checkpoint['failure_count'] = $failures;
            $checkpoint['first_error_at'] = $firstErrorAt;
            if ($notify) {
                $checkpoint['failure_notified'] = true;
            }
            $checkpoint['next_at'] = time() + self::ingestionBackoffSeconds($failures);
            $checkpoint['last_error'] = $reason;
            $fresh['ingestion'] = $checkpoint;
            $fresh['state'] = Conversation::STATE_INGESTING;
            $fresh['creating_at'] = 0;
            $this->conversation->save($from, $fresh);
            if ($notify) {
                try {
                    $this->sendText($from, Messages::t('ingestion_failure', ['reason' => $reason]));
                } catch (\Throwable $notifyError) {
                    $this->log->error('ingestion_notify_failed', [
                        'corr' => Logger::correlationId($from),
                        'error' => $notifyError->getMessage(),
                    ]);
                }
            }

            return false;
        } finally {
            $this->store->releaseClaim($claim);
        }
    }

    private function saveIngestionCheckpoint(string $from, array $checkpoint): array
    {
        $fresh = $this->conversation->get($from);
        $fresh['state'] = Conversation::STATE_INGESTING;
        $fresh['ingestion'] = $checkpoint;
        $this->conversation->save($from, $fresh);

        return $fresh;
    }

    private static function ingestionBackoffSeconds(int $failures): int
    {
        $exp = max(0, min(8, $failures - 1));
        return min(self::INGESTION_BACKOFF_MAX_SECONDS, self::INGESTION_BACKOFF_BASE_SECONDS * (2 ** $exp));
    }

    /**
     * Run the resumable pipeline on a self-contained $data snapshot.
     *
     * When CMS mode is active, the CMS owns media upload and WooCommerce product
     * creation/publishing (eliminating duplicate WordPress uploads). In legacy
     * hybrid mode, any WP attachment IDs returned from draft creation are
     * forwarded to the CMS so Publisher reuses them instead of re-uploading.
     *
     * @param callable(array): void $persist
     */
    private function runIngestionSteps(string $from, array $data, array $ingestion, callable $persist): array
    {
        $pipelineStart = microtime(true);
        $metrics = is_array($ingestion['metrics'] ?? null) ? $ingestion['metrics'] : [];
        $submissionId = trim((string) ($ingestion['submission_id'] ?? ($data['submission_id'] ?? $data['ref'] ?? '')));
        $ref = (string) ($ingestion['ref'] ?? strtoupper(substr($submissionId, 0, 8)));
        $ingestion['ref'] = $ref;
        $ingestion['submission_id'] = $submissionId;
        $data['ref'] = $ref;
        $data['ingestion'] = $ingestion;

        // Authoritative single-upload rule: when CMS mode is active, skip creating
        // a WooCommerce draft and uploading images here — let CMS do it once.
        if (!$this->cmsMode && (!is_array($ingestion['woo'] ?? null) || (int) ($ingestion['woo']['id'] ?? 0) <= 0)) {
            if (count((array) ($data['images'] ?? [])) === 0) {
                throw new \RuntimeException('at least one product photo is required');
            }
            $t0 = microtime(true);
            $payload = $this->productPayload($from, $data);
            $result = $this->products->createProduct($payload, (array) $data['images'], 'draft', $submissionId);
            $metrics['woo_draft_ms'] = (int) round((microtime(true) - $t0) * 1000);
            $wooId = (int) ($result['id'] ?? 0);
            if ($wooId <= 0) {
                throw new \RuntimeException('WooCommerce did not return a draft id');
            }
            $ingestion['woo'] = [
                'id' => $wooId,
                'status' => (string) ($result['status'] ?? 'draft'),
                'permalink' => (string) ($result['permalink'] ?? ''),
                'reconciled' => (bool) ($result['reconciled'] ?? false),
                'media_ids' => array_values(array_map('intval', (array) ($result['media_ids'] ?? []))),
            ];
            $ingestion['metrics'] = $metrics;
            $data['ingestion'] = $ingestion;
            $persist($data);
            $this->log->info('ingestion_woo_draft_created', [
                'corr' => Logger::correlationId($from),
                'submission_id' => $submissionId,
                'woo_id' => $wooId,
                'duration_ms' => $metrics['woo_draft_ms'],
                'media_ids_count' => count($ingestion['woo']['media_ids']),
            ]);
        }

        if (empty($ingestion['intake_done'])) {
            if ($this->cms === null) {
                throw new \RuntimeException('CMS not configured');
            }
            $t0 = microtime(true);
            $payload = $this->cmsIntakePayload($from, $data);
            $payload['ref'] = $ref;
            $wooId = (int) ($ingestion['woo']['id'] ?? 0);
            if ($wooId > 0) {
                $payload['woo_product_id'] = $wooId;
                $payload['woo_draft_id'] = $wooId;
            }
            $result = $this->cms->intake($payload);
            $metrics['intake_ms'] = (int) round((microtime(true) - $t0) * 1000);
            if (($result['ok'] ?? false) !== true) {
                throw new \RuntimeException(trim((string) ($result['error'] ?? 'unknown CMS error')));
            }
            $ingestion['intake_done'] = true;
            $ingestion['metrics'] = $metrics;
            $data['ingestion'] = $ingestion;
            $persist($data);
            $this->log->info('ingestion_intake_done', [
                'corr' => Logger::correlationId($from),
                'ref' => $ref,
                'duration_ms' => $metrics['intake_ms'],
            ]);
        }

        $done = is_array($ingestion['media_done'] ?? null) ? $ingestion['media_done'] : [];
        $knownMediaIds = array_values(array_map('intval', (array) ($ingestion['woo']['media_ids'] ?? [])));
        $imageIndex = 0;
        $pending = [];
        foreach ($this->ingestionMediaEntries($data) as $entry) {
            $checksum = hash('sha256', $entry['base64']);
            $key = hash('sha256', $entry['type'] . "\0" . $entry['name'] . "\0" . $entry['base64']);
            $entry['checksum'] = $checksum;
            if (($entry['type'] ?? '') === 'image') {
                if (isset($knownMediaIds[$imageIndex]) && $knownMediaIds[$imageIndex] > 0) {
                    $entry['attachment_id'] = $knownMediaIds[$imageIndex];
                }
                $imageIndex++;
            }
            if (isset($done[$key])) {
                continue;
            }
            $pending[$key] = $entry;
        }

        if ($pending !== []) {
            if ($this->cms === null) {
                throw new \RuntimeException('CMS not configured');
            }
            $t0 = microtime(true);
            $results = $this->cms->mediaBatch($ref, $pending, $this->cmsMediaConcurrency);
            $metrics['media_transfer_ms'] = (int) ($metrics['media_transfer_ms'] ?? 0) + (int) round((microtime(true) - $t0) * 1000);
            $metrics['media_count'] = count($done) + count(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
            $firstError = '';
            foreach ($results as $key => $result) {
                if (($result['ok'] ?? false) === true) {
                    $done[$key] = time();
                } elseif ($firstError === '') {
                    $firstError = trim((string) ($result['error'] ?? ($pending[$key]['type'] ?? 'media') . ' upload failed'));
                }
            }
            $ingestion['media_done'] = $done;
            $ingestion['metrics'] = $metrics;
            $data['ingestion'] = $ingestion;
            $persist($data);
            if ($firstError !== '') {
                throw new \RuntimeException($firstError);
            }
        }

        if (empty($ingestion['finalize_done'])) {
            if ($this->cms === null) {
                throw new \RuntimeException('CMS not configured');
            }
            $t0 = microtime(true);
            $finalize = $this->cms->finalize($ref);
            $metrics['finalize_ms'] = (int) round((microtime(true) - $t0) * 1000);
            $metrics['total_ms'] = (int) round((microtime(true) - $pipelineStart) * 1000);
            $status = strtoupper((string) ($finalize['status'] ?? ''));
            if (($finalize['ok'] ?? false) !== true && !self::cmsFinalizeTerminal($finalize)) {
                throw new \RuntimeException(trim((string) ($finalize['error'] ?? 'CMS finalize failed')));
            }
            $ingestion['finalize_done'] = true;
            $ingestion['published'] = ($finalize['published'] ?? false) === true;
            $ingestion['publish_status'] = $status;
            $ingestion['publish_error'] = mb_substr((string) ($finalize['error'] ?? ''), 0, 300);
            $ingestion['publish_product_id'] = (int) ($finalize['product_id'] ?? 0);
            $ingestion['publish_permalink'] = (string) ($finalize['permalink'] ?? '');
            $ingestion['metrics'] = $metrics;
            $data['ingestion'] = $ingestion;
            $persist($data);
            $this->log->info('ingestion_finalize_done', [
                'corr' => Logger::correlationId($from),
                'ref' => $ref,
                'status' => $status,
                'published' => $ingestion['published'],
                'metrics' => $metrics,
            ]);
        }

        return $data;
    }

    /**
     * Drain queued ingestion jobs (async mode). Each job is self-contained and
     * owns its staged media files, so it never blocks a sender's new submission.
     */
    private function drainJobs(): int
    {
        $processed = 0;
        $jobs = $this->store->allJobs();
        usort($jobs, static fn(array $a, array $b): int => ((int)($a['created_at'] ?? 0)) <=> ((int)($b['created_at'] ?? 0)));
        foreach ($jobs as $job) {
            $ref = (string) ($job['ref'] ?? '');
            $from = (string) ($job['from'] ?? '');
            $kind = (string) ($job['kind'] ?? 'ingest');
            if ($ref === '' || $from === '') {
                continue;
            }
            if ((int) ($job['next_at'] ?? 0) > time()) {
                continue;
            }
            if ($kind === 'awaiting_input' || $kind === 'dead_letter') {
                continue;
            }
            $ok = $kind === 'analyze' ? $this->processAnalysisJob($ref) : $this->processIngestionJob($ref);
            if ($ok) {
                $processed++;
                // linear: process one job per tick pass to avoid starvation/races
                break;
            }
        }
        $this->gcAbandonedSubmissions();
        return $processed;
    }

    private function processAnalysisJob(string $ref): bool
    {
        $claim = 'job:' . $ref;
        if (!$this->store->claim($claim, 300)) {
            return false;
        }
        try {
            $job = $this->store->get('job:' . $ref);
            if (!is_array($job) || ($job['kind'] ?? '') !== 'analyze') {
                return false;
            }
            $from = (string) ($job['from'] ?? '');
            $snapshot = is_array($job['data'] ?? null) ? $job['data'] : null;
            $lock = $this->store->lock('sender:' . $from);
            try {
                $data = $this->conversation->get($from);
                $same = (($data['state'] ?? '') === Conversation::STATE_ANALYZING && $this->submissionRef($data) === $ref);
                if (!$same && $snapshot !== null) {
                    // Sender moved on to product B; run analysis from snapshot.
                    $this->store->unlock($lock);
                    $lock = null;
                    $data = $this->runAnalysisOnSnapshot($from, $snapshot);
                    $data['ref'] = $ref;
                    $data['submission_id'] = $ref;
                    $ingestionReady = ($this->ingestionEnabled || $this->cmsMode)
                        && ($data['state'] ?? '') === Conversation::STATE_INGESTING;
                    if ($ingestionReady) {
                        $job['kind'] = 'ingest';
                        $job['data'] = $data;
                        $job['updated_at'] = time();
                        $job['next_at'] = 0;
                        $this->store->set('job:' . $ref, $job);
                        $this->store->releaseClaim($claim);
                        return $this->processIngestionJob($ref);
                    }
                    // Needs clarification/preview: attach if sender is free, else park.
                    $lock2 = $this->store->lock('sender:' . $from);
                    try {
                        $session = $this->conversation->get($from);
                        $sessionState = (string) ($session['state'] ?? Conversation::STATE_IDLE);
                        $sessionRef = (string) ($session['submission_id'] ?? '');
                        $busy = !in_array($sessionState, [Conversation::STATE_IDLE, Conversation::STATE_COLLECTING, Conversation::STATE_LANG_SELECT], true)
                            && $sessionRef !== $ref;
                        $hasDraft = !empty($session['images']) || !empty($session['video_clips']) || !empty(trim((string)($session['raw_text'] ?? ''))) || !empty($session['text_lines']);
                        if ($busy || ($hasDraft && $sessionRef !== $ref)) {
                            $job['kind'] = 'awaiting_input';
                            $job['data'] = $data;
                            $job['updated_at'] = time();
                            $this->store->set('job:' . $ref, $job);
                            $prompt = $this->activePromptForData($data);
                            $msg = "Ref #" . strtoupper(substr($ref,0,8)) . " needs one detail before publishing.";
                            if ($prompt !== '') { $msg .= "\n\n" . $prompt; }
                            $msg .= "\n\nReply with the answer. Send CANCEL to skip this submission.";
                            $this->notifySafely($from, $msg, 'analysis_parked');
                            return true;
                        }
                        $this->conversation->save($from, $data);
                        $this->store->delete('job:' . $ref);
                    } finally {
                        $this->store->unlock($lock2);
                    }
                    return true;
                }
                if (!$same) {
                    $this->store->delete('job:' . $ref);
                    return false;
                }
                $this->currentFrom = $from;
                $this->analyzeStep($from, $data);
            } finally {
                if ($lock !== null) {
                    $this->store->unlock($lock);
                }
            }
            $current = $this->store->get('job:' . $ref);
            if (is_array($current) && (($current['kind'] ?? '') === 'analyze')) {
                $this->store->delete('job:' . $ref);
            }
            return true;
        } catch (\Throwable $e) {
            $this->log->error('analysis_job_failed', ['ref' => $ref, 'error' => $e->getMessage()]);
            $job = $this->store->get('job:' . $ref);
            if (is_array($job)) {
                $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
                $job['next_at'] = time() + 5;
                $job['last_error'] = $this->trimReason($e->getMessage());
                $this->store->set('job:' . $ref, $job);
            }
            return false;
        } finally {
            $this->store->releaseClaim($claim);
        }
    }

    /**
     * Run AI analysis on a submission snapshot (no sender-session dependency).
     * May send WhatsApp messages (questions/errors) to $from.
     */
    private function runAnalysisOnSnapshot(string $from, array $data): array
    {
        $this->currentFrom = $from;
        $data['state'] = Conversation::STATE_ANALYZING;
        $data['analyzing_at'] = time();
        $data['auto_analyze_at'] = 0;

        $aiImages = [];
        foreach (array_slice($data['images'] ?? [], 0, 1) as $img) {
            $file = (string) ($img['file'] ?? '');
            if (!empty($img['base64'])) {
                $aiImages[] = $this->images->forAnalysis($img);
                continue;
            }
            if ($file !== '' && is_file($file)) {
                $bytes = @file_get_contents($file);
                if (is_string($bytes) && $bytes !== '') {
                    $aiImages[] = $this->images->forAnalysis([
                        'name' => (string) ($img['name'] ?? basename($file)),
                        'mime' => (string) ($img['mime'] ?? 'image/jpeg'),
                        'base64' => base64_encode($bytes),
                    ]);
                }
            }
        }
        foreach ($data['video_frames'] ?? [] as $frame) {
            if (($frame['base64'] ?? '') === '') continue;
            $aiImages[] = [
                'name' => (string) ($frame['name'] ?? 'video-frame.jpg'),
                'mime' => (string) ($frame['mime'] ?? 'image/jpeg'),
                'base64' => (string) $frame['base64'],
            ];
        }
        if ($aiImages === [] && empty($data['raw_text'])) {
            $data['state'] = Conversation::STATE_COLLECTING;
            $this->notifySafely($from, Messages::t('analyze_requires_media'), 'analyze_requires_media');
            return $data;
        }

        $input = $data['fields'] ?? [];
        if (!empty($data['text_lines'])) {
            $input['text'] = implode("\n", $data['text_lines']);
        }

        $hints = [];
        try {
            $taxonomy = $this->categoryService->taxonomy();
            $hints = $taxonomy?->flattenForPrompt(120) ?? [];
        } catch (\Throwable $e) {
            $this->log->warn('taxonomy_hints_unavailable', [
                'corr' => Logger::correlationId($from),
                'error' => $e->getMessage(),
            ]);
        }

        $startedAt = microtime(true);
        try {
            $analysis = $this->analyzer->analyze($aiImages, $input, $hints);
        } catch (\Throwable $e) {
            $this->log->error('analysis_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
            $data['state'] = Conversation::STATE_COLLECTING;
            $data['analyzing_at'] = 0;
            $data['auto_analyze_at'] = 0;
            $data['analysis_error'] = $this->trimReason($e->getMessage());
            return $data;
        }

        $this->log->info('analysis_complete', [
            'corr' => Logger::correlationId($from),
            'images' => count($aiImages),
            'hints' => count($hints),
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        // User-provided facts always win over AI suggestions.
        foreach (['title', 'description', 'short_description'] as $field) {
            if (!empty($data['fields'][$field])) {
                $analysis[$field] = $data['fields'][$field];
                $analysis['generated_fields'] = array_values(array_diff($analysis['generated_fields'] ?? [], [$field]));
            }
        }
        if (!empty($data['fields']['category'])) {
            $analysis['category'] = $data['fields']['category'];
            $analysis['generated_fields'] = array_values(array_diff($analysis['generated_fields'] ?? [], ['category']));
        }
        if (!empty($data['fields']['mrp'])) {
            $analysis['mrp'] = $data['fields']['mrp'];
            $analysis['price'] = $data['fields']['mrp'];
        }
        if (!empty($data['fields']['sale_price'])) {
            $analysis['sale_price'] = $data['fields']['sale_price'];
        }
        if (!empty($data['fields']['currency'])) {
            $analysis['currency'] = $data['fields']['currency'];
        }

        $descClean = DescriptionSanitizer::sanitize((string) ($analysis['description'] ?? ''));
        $analysis['description'] = $descClean['text'];
        $shortClean = DescriptionSanitizer::sanitize((string) ($analysis['short_description'] ?? ''));
        $analysis['short_description'] = $shortClean['text'];
        $copyIssues = array_values(array_unique(array_merge($descClean['issues'], $shortClean['issues'])));
        if ($copyIssues !== []) {
            $analysis['copy_issues'] = $copyIssues;
        }

        $audience = Audience::infer(
            $analysis,
            $data['text_lines'] ?? [],
            (string) ($analysis['category_path'] ?? '')
        );
        $data['audience'] = [
            'value' => $audience['value'],
            'source' => $audience['source'],
            'confidence' => $audience['confidence'],
        ];

        $data['analysis'] = $analysis;
        $data['raw_text'] = implode("\n", $data['text_lines'] ?? []);
        $data['text_lines'] = [];
        $data['analysis_seq'] = (int) ($data['collect_seq'] ?? 0);
        $data['analyzed_seq'] = (int) ($data['collect_seq'] ?? 0);
        $data['analyzed_lines'] = 0;
        $data['analyzing_at'] = 0;

        $typed = trim((string) ($data['fields']['category'] ?? ''));
        $audValue = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);
        if ($typed !== '' && !in_array(mb_strtoupper($typed, 'UTF-8'), ['NONE', 'SKIP'], true)) {
            $resolved = $this->categoryService->resolveTyped($typed, $audValue);
            if ($resolved !== null && $resolved['confidence'] >= 0.55) {
                $data['category'] = $this->categoryRow($resolved, 'typed');
                $data['analysis']['category'] = $resolved['name'];
            }
        } elseif (empty($data['category']['id'])) {
            try {
                $match = $this->categoryService->autoAssign($analysis, $audValue);
                if ($match !== null && empty($match['needs_confirmation'])) {
                    $data['category'] = $this->categoryRow($match, 'auto');
                }
            } catch (\Throwable $e) {
                // Keep category empty/suggested without blocking ingestion.
            }
        }
        $data['category_menu'] = null;

        // move to validation/ingestion decision without saving to session store here
        return $this->validateAndPreviewSnapshot($from, $data);
    }

    private function processIngestionJob(string $ref): bool
    {
        $claim = 'job:' . $ref;
        if (!$this->store->claim($claim, 300)) {
            return false;
        }

        try {
            $job = $this->store->get('job:' . $ref);
            if (!is_array($job) || empty($job['__job'])) {
                return false;
            }
            if (($job['kind'] ?? 'ingest') !== 'ingest') {
                return false;
            }
            $from = (string) ($job['from'] ?? '');
            $data = is_array($job['data'] ?? null) ? $job['data'] : null;
            $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : [];
            if ($from === '' || $data === null) {
                $this->store->delete('job:' . $ref);
                return false;
            }
            $this->currentFrom = $from;

            $data = $this->runIngestionSteps($from, $data, $ingestion, function (array $d) use ($ref, $from): void {
                $this->saveJobCheckpoint($ref, $from, $d);
            });
            $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : $ingestion;

            $published = !empty($ingestion['published']);
            $publishStatus = strtoupper((string) ($ingestion['publish_status'] ?? ''));
            if ($published) {
                $key = 'ingestion_published';
                $vars = ['ref' => $ref, 'product_id' => (string) ((int) ($ingestion['publish_product_id'] ?? 0))];
            } elseif ($publishStatus === 'FAILED' || $publishStatus === 'CANCELLED') {
                $key = 'ingestion_publish_failed';
                $vars = [
                    'ref' => $ref,
                    'woo_id' => (string) ((int) ($ingestion['woo']['id'] ?? 0)),
                    'reason' => mb_substr((string) ($ingestion['publish_error'] ?? 'publish failed'), 0, 160),
                ];
            } else {
                $wooId = (int) ($ingestion['woo']['id'] ?? 0);
                if ($wooId <= 0 && $this->cmsMode) {
                    $key = empty($ingestion['failure_notified']) ? 'ingestion_cms_saved' : 'ingestion_cms_recovered';
                    $title = trim((string) ($data['analysis']['title'] ?? $data['fields']['title'] ?? ''));
                    $price = trim((string) ($data['fields']['sale_price'] ?? $data['fields']['mrp'] ?? $data['fields']['price'] ?? ''));
                    $parts = [];
                    if ($title !== '') {
                        $parts[] = $title;
                    }
                    if ($price !== '') {
                        $parts[] = '₹' . $price;
                    }
                    $mediaPhrase = $this->mediaPhrase($data);
                    if ($mediaPhrase !== '') {
                        $parts[] = $mediaPhrase;
                    }
                    $vars = ['ref' => strtoupper(substr($ref, 0, 8)), 'summary' => implode(' · ', $parts)];
                } else {
                    $key = empty($ingestion['failure_notified']) ? 'ingestion_success' : 'ingestion_recovered';
                    $vars = ['ref' => $ref, 'woo_id' => (string) $wooId];
                }
            }
            $this->sendText($from, Messages::t($key, $vars));

            $this->deleteMediaFiles($data);
            $this->store->delete('job:' . $ref);
            if ($from !== '') {
                $lockAfter = $this->store->lock('sender:' . $from);
                try {
                    $cur = $this->conversation->get($from);
                    if ((string) ($cur['submission_id'] ?? '') === $ref) {
                        $this->conversation->reset($from);
                        $fresh = $this->conversation->fresh();
                        $fresh['state'] = Conversation::STATE_COLLECTING;
                        $fresh['submission_id'] = bin2hex(random_bytes(8));
                        $fresh['epoch'] = substr($fresh['submission_id'], 0, 6);
                        $fresh['created_at'] = time();
                        $this->conversation->save($from, $fresh);
                    }
                } finally {
                    $this->store->unlock($lockAfter);
                }
            }
            $this->log->info('ingestion_job_complete', ['corr' => Logger::correlationId($from), 'ref' => $ref]);

            return true;
        } catch (\Throwable $e) {
            $reason = $this->trimReason($e->getMessage());
            $this->log->error('ingestion_job_failed', ['ref' => $ref, 'error' => $reason]);
            $job = $this->store->get('job:' . $ref);
            if (!is_array($job) || empty($job['__job'])) {
                return false;
            }
            $from = (string) ($job['from'] ?? '');
            $data = is_array($job['data'] ?? null) ? $job['data'] : [];
            $ingestion = is_array($data['ingestion'] ?? null) ? $data['ingestion'] : [];
            $failures = (int) ($ingestion['failure_count'] ?? 0) + 1;
            $firstErrorAt = (int) ($ingestion['first_error_at'] ?? 0);
            if ($firstErrorAt <= 0) {
                $firstErrorAt = time();
            }
            $notify = empty($ingestion['failure_notified']) && (time() - $firstErrorAt) >= self::INGESTION_NOTIFY_AFTER_SECONDS;
            $deadLetter = $failures >= $this->ingestionMaxRetries;
            $ingestion['failure_count'] = $failures;
            $ingestion['first_error_at'] = $firstErrorAt;
            $ingestion['next_at'] = $deadLetter ? 0 : time() + self::ingestionBackoffSeconds($failures);
            $ingestion['last_error'] = $reason;
            if ($deadLetter) {
                $ingestion['dead_letter_at'] = time();
                $job['kind'] = 'dead_letter';
                $notify = empty($ingestion['failure_notified']);
            }
            if ($notify) {
                $ingestion['failure_notified'] = true;
            }
            $data['ingestion'] = $ingestion;
            $job['data'] = $data;
            $job['attempts'] = $failures;
            $job['next_at'] = $ingestion['next_at'];
            $job['updated_at'] = time();
            $job['last_error'] = $reason;
            $this->store->set('job:' . $ref, $job);
            if ($deadLetter) {
                $this->log->error('ingestion_job_dead_letter', [
                    'ref' => $ref,
                    'attempts' => $failures,
                    'error' => $reason,
                ]);
            }
            if ($notify && $from !== '') {
                try {
                    $this->sendText($from, Messages::t('ingestion_failure', ['reason' => $reason]));
                } catch (\Throwable $notifyError) {
                    $this->log->error('ingestion_notify_failed', ['ref' => $ref, 'error' => $notifyError->getMessage()]);
                }
            }

            return false;
        } finally {
            $this->store->releaseClaim($claim);
        }
    }

    private function saveJobCheckpoint(string $ref, string $from, array $data): void
    {
        $job = $this->store->get('job:' . $ref);
        if (!is_array($job) || empty($job['__job'])) {
            $job = ['__job' => true, 'ref' => $ref, 'from' => $from, 'created_at' => time()];
        }
        $job['data'] = $data;
        $job['from'] = $from;
        $job['updated_at'] = time();
        $this->store->set('job:' . $ref, $job);
    }

    private function ingestionMediaEntries(array $data): array
    {
        $entries = [];
        foreach ((array) ($data['images'] ?? []) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $base64 = (string) ($image['base64'] ?? '');
            $file = (string) ($image['file'] ?? '');
            if ($base64 === '' && $file !== '' && is_file($file)) {
                $bytes = @file_get_contents($file);
                $base64 = $bytes === false ? '' : base64_encode($bytes);
            }
            if ($base64 === '') {
                continue;
            }
            $entries[] = [
                'type' => 'image',
                'name' => (string) ($image['name'] ?? 'image.jpg'),
                'mime' => (string) ($image['mime'] ?? 'image/jpeg'),
                'base64' => $base64,
            ];
        }
        foreach ($this->videoUploadEntries($data) as $video) {
            $entries[] = [
                'type' => 'video',
                'name' => (string) ($video['name'] ?? 'video.mp4'),
                'mime' => (string) ($video['mime'] ?? 'video/mp4'),
                'base64' => (string) ($video['base64'] ?? ''),
            ];
        }
        $thumbs = [];
        foreach ((array) ($data['video_frames'] ?? []) as $frame) {
            if (!is_array($frame)) {
                continue;
            }
            $videoId = (string) ($frame['video_id'] ?? '');
            $frameBase64 = (string) ($frame['base64'] ?? '');
            if ($videoId === '' || $frameBase64 === '' || isset($thumbs[$videoId])) {
                continue;
            }
            $thumbs[$videoId] = [
                'type' => 'video_thumb',
                'name' => 'thumb-' . $videoId . '.jpg',
                'mime' => (string) ($frame['mime'] ?? 'image/jpeg'),
                'base64' => $frameBase64,
            ];
        }
        foreach ($thumbs as $thumb) {
            $entries[] = $thumb;
        }

        return $entries;
    }

    // --------------------------------------------------------------- preview

    private function buildPreview(string $from, array $data): void
    {
        $data['state'] = Conversation::STATE_PREVIEW_READY;
        $data['version'] = (int) $data['version'] + 1;
        $data['pending_questions'] = [];
        $data['auto_analyze_at'] = 0;
        $this->conversation->save($from, $data);

        $this->sendText($from, $this->previewText($data));
        $this->sendActions($from, $data);
    }

    private function sendActions(string $from, array $data): void
    {
        if (!empty($data['cms_error'])) {
            $this->sendCmsFailureActions($from, $data);

            return;
        }
        $epoch = (string) $data['epoch'];
        $version = (int) $data['version'];

        $buttons = [
            ['id' => "ACT:DRAFT:{$epoch}:{$version}", 'title' => Messages::t('btn_draft')],
        ];
        $buttons[] = ['id' => "ACT:CANCEL:{$epoch}:{$version}", 'title' => Messages::t('btn_cancel')];
        if ($this->enablePublish) {
            $buttons[] = ['id' => "ACT:PUBLISH:{$epoch}:{$version}", 'title' => Messages::t('btn_publish')];
        }

        // Exact order: Draft, Cancel, Publish. Use buttons (max 3).
        $prompt = Messages::t($this->enablePublish ? 'confirm_prompt' : 'confirm_prompt_no_publish');

        try {
            $this->sendButtons($from, $prompt, $buttons);
        } catch (\Throwable $e) {
            $this->log->warn('buttons_send_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
            $this->sendText($from, Messages::t($this->enablePublish ? 'confirm_prompt' : 'confirm_prompt_no_publish') . "\n\nReply DRAFT / " . ($this->enablePublish ? 'PUBLISH / ' : '') . "CANCEL — or EDIT to change details.");
        }
    }

    private function sendCmsFailureActions(string $from, array $data): void
    {
        $epoch = (string) $data['epoch'];
        $version = (int) $data['version'];
        $buttons = [
            ['id' => "ACT:RETRY:{$epoch}:{$version}", 'title' => Messages::t('btn_retry')],
            ['id' => "ACT:EDIT:{$epoch}:{$version}", 'title' => Messages::t('btn_edit')],
            ['id' => "ACT:CANCEL:{$epoch}:{$version}", 'title' => Messages::t('btn_cancel')],
        ];

        try {
            $this->sendButtons($from, Messages::t('cms_retry_only'), $buttons);
        } catch (\Throwable $e) {
            $this->log->warn('buttons_send_failed', ['corr' => Logger::correlationId($from), 'error' => $e->getMessage()]);
            $this->sendText($from, Messages::t('cms_retry_only'));
        }
    }

    private function previewText(array $data): string
    {
        $analysis = $data['analysis'] ?? [];
        $fields = $data['fields'];

        $title = (string) ($fields['title'] ?? $analysis['title'] ?? '');
        $description = (string) ($fields['description'] ?? $analysis['description'] ?? '');

        // Values are shown exactly as they will be published. No provenance
        // label is attached: the preview is the operator's copy, not a report
        // on who wrote it.
        $val = function (string $value): string {
            $value = trim($value);

            return $value === '' ? Messages::t('value_none') : $value;
        };

        $currency = (string) ($data['currency'] ?? $fields['currency'] ?? $data['store_currency'] ?? 'INR');
        $mrp = trim((string) ($fields['mrp'] ?? $fields['price'] ?? ''));
        $sale = trim((string) ($fields['sale_price'] ?? ''));
        $mrpText = $mrp === ''
            ? Messages::t('value_none')
            : PriceNormalizer::display($mrp, $currency);
        $saleText = $sale === '' ? '' : PriceNormalizer::display($sale, $currency);
        $marginText = trim((string) ($fields['margin'] ?? ''));
        $marginOn = $this->marginEnabled((string) ($data['from'] ?? ''));
        $discountPercent = ($marginOn && $marginText !== '' && $sale !== '' && $mrp !== '')
            ? MarginCalculator::discountPercent((float) $sale, (int) $mrp)
            : 0;

        $audience = $data['audience'] ?? ['value' => Audience::UNKNOWN, 'source' => 'none'];

        $categoryLabel = trim((string) ($data['category']['label'] ?? ''));
        if ($categoryLabel === '') {
            $categoryLabel = trim((string) ($data['category']['name'] ?? ''));
        }
        if ($categoryLabel === '' && !empty($data['category']['skipped'])) {
            $categoryLabel = Messages::t('category_skipped_label');
        }

        $tags = array_slice(array_values(array_filter(array_map(
            static fn ($tag): string => trim((string) $tag),
            (array) ($analysis['tags'] ?? [])
        ), static fn (string $tag): bool => $tag !== '')), 0, 10);
        $retailerTag = trim((string) ($data['retailer_tag'] ?? ''));

        $lines = [
            Messages::t('preview_header'),
            '───────────────',
        ];
        $photos = count($data['images'] ?? []);
        if ($photos > 0) {
            $lines[] = Messages::t('label_images') . ': ' . $photos . ' (featured: #1)';
        }
        $videos = count($data['videos'] ?? []);
        if ($videos > 0) {
            $videoNote = $this->videoMode === 'none' ? ' (analysis only)' : (
                $this->videoMode === 'gallery' ? ' (shown in the photo gallery)' : ' (shown on the product page)'
            );
            $lines[] = Messages::t('label_videos') . ': ' . $videos . $videoNote;
        }
        $lines[] = Messages::t('label_title') . ': ' . $val($title);
        $lines[] = Messages::t('label_description') . ':';
        $lines[] = $this->wrap($val($description), 58);
        $lines[] = Messages::t('label_mrp') . ': ' . $mrpText;
        if ($saleText !== '') {
            $lines[] = Messages::t('label_sale') . ': ' . $saleText;
        }
        if ($marginOn && $marginText !== '') {
            $lines[] = Messages::t('label_margin') . ': ' . PriceNormalizer::display($marginText, $currency);
            if ($discountPercent > 0) {
                $lines[] = Messages::t('label_discount') . ': ' . $discountPercent . '%';
            }
        }
        $lines[] = Messages::t('label_category') . ': ' . ($categoryLabel !== '' ? $categoryLabel : Messages::t('value_none'));
        $lines[] = Messages::t('label_audience') . ': ' . $this->audienceText($data);

        if ($tags !== []) {
            $lines[] = Messages::t('label_tags') . ': ' . implode(', ', $tags);
        }
        if ($retailerTag !== '') {
            $lines[] = Messages::t('label_retailer_tag') . ': ' . $retailerTag;
        }

        $warnings = array_merge($analysis['inconsistencies'] ?? [], $analysis['warnings'] ?? []);
        if (($data['category']['id'] ?? null) === null
            && empty($data['category']['skipped'])
            && $categoryLabel !== '') {
            $warnings[] = (string) preg_replace('/^\x{2022}\s*/u', '', Messages::t('category_not_attached', ['name' => $categoryLabel]));
        }
        if (($data['currency_issue'] ?? '') === 'mismatch') {
            $warnings[] = Messages::t('currency_mismatch', [
                'used' => (string) $currency,
                'store' => (string) ($data['store_currency'] ?? '?'),
            ]);
        }
        // A video is never a product image, so a video-only submission needs a
        // real photo before it can be saved.
        if (count($data['images'] ?? []) === 0) {
            $warnings[] = Messages::t('missing_image');
        }
        if (in_array('sale_not_below_mrp', $data['price_issues'] ?? [], true)) {
            $warnings[] = (string) preg_replace('/^\x{2022}\s*/u', '', Messages::t('sale_not_below_mrp'));
        }
        if (array_intersect(
            ['multiple_mrp_labels', 'ambiguous_unlabeled_prices', 'derived_mrp_differs_from_explicit'],
            $data['price_issues'] ?? []
        ) !== []) {
            $warnings[] = Messages::t('mrp_needs_check');
        }
        if (array_intersect($analysis['copy_issues'] ?? [], ['removed_ai_meta', 'removed_emoji', 'removed_markup', 'removed_template_opener']) !== []) {
            $warnings[] = Messages::t('description_cleaned');
        }
        if ($audience['source'] === 'inferred') {
            $warnings[] = Messages::t('audience_inferred_hint');
        }

        if ($warnings !== []) {
            $lines[] = '';
            $lines[] = Messages::t('warnings_header') . ':';
            foreach ($warnings as $warning) {
                $lines[] = '• ' . $warning;
            }
        }

        return implode(PHP_EOL, $lines);
    }

    private function audienceText(array $data): string
    {
        $value = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);
        $source = (string) ($data['audience']['source'] ?? 'none');
        $label = Audience::label($value);

        if ($source === 'user' || $source === 'confirmed') {
            return $label . '  (' . Messages::t('audience_confirmed') . ')';
        }
        if ($source === 'inferred') {
            return $label . '  (' . Messages::t('audience_inferred') . ')';
        }

        return $label;
    }

    private function onPreviewText(string $from, array $data, string $upper, string $text): void
    {
        if (!empty($data['cms_error'])) {
            if (in_array($upper, self::EDIT_COMMANDS, true)) {
                $this->startEditing($from, $data);

                return;
            }
            $this->sendText($from, Messages::t('cms_retry_only'));
            $this->sendCmsFailureActions($from, $data);

            return;
        }
        if (in_array($upper, self::DRAFT_COMMANDS, true)) {
            $this->createProductAction($from, $data, 'draft');

            return;
        }
        if (in_array($upper, self::PUBLISH_COMMANDS, true)) {
            $this->startPublish($from, $data);

            return;
        }
        if (in_array($upper, self::EDIT_COMMANDS, true)) {
            $this->startEditing($from, $data);

            return;
        }
        if (in_array($upper, self::CANCEL_COMMANDS, true)) {
            $this->cancel($from);

            return;
        }

        // Inline audience / price corrections are applied and re-previewed.
        $before = $data['fields'];
        $data = $this->absorbText($data, $text);
        if (json_encode($before) !== json_encode($data['fields']) || ($data['audience']['source'] ?? '') === 'user') {
            $this->conversation->save($from, $data);
            $this->resolveCategoryThenValidate($from, $data);

            return;
        }

        $this->sendActions($from, $data);
    }

    private function startEditing(string $from, array $data): void
    {
        $data['state'] = Conversation::STATE_EDITING;
        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t('editing_prompt'));
    }

    private function startPublish(string $from, array $data): void
    {

        if (!$this->enablePublish) {
            $this->sendText($from, Messages::t('publish_disabled'));
            $this->sendActions($from, $data);

            return;
        }

        if (!$this->publishConfirm) {
            $this->createProductAction($from, $data, 'publish');

            return;
        }

        $title = (string) ($data['fields']['title'] ?? $data['analysis']['title'] ?? '');
        $this->sendButtons(
            $from,
            Messages::t('publish_confirm_body', ['title' => $title]),
            [
                ['id' => "PUB_CONFIRM:{$data['epoch']}:{$data['version']}", 'title' => Messages::t('btn_confirm_publish')],
                ['id' => 'PUB_BACK', 'title' => Messages::t('btn_back')],
            ]
        );
    }

    // ------------------------------------------------------------- creation

    private function productPayload(string $from, array &$data): array
    {
        $analysis = $data['analysis'] ?? [];
        $fields = $data['fields'];

        $description = trim((string) ($fields['description'] ?? $analysis['description'] ?? ''));
        $shortDescription = trim((string) ($fields['short_description'] ?? $analysis['short_description'] ?? ''));
        if ($shortDescription === '') {
            $shortDescription = $description;
        }
        $payload = [
            'title' => trim((string) ($fields['title'] ?? $analysis['title'] ?? '')),
            'description' => '',
            'short_description' => $shortDescription,
            'mrp' => PriceNormalizer::format((string) ($fields['mrp'] ?? $fields['price'] ?? '')) ?? '',
            'sale_price' => PriceNormalizer::format((string) ($fields['sale_price'] ?? '')) ?? '',
            'currency' => (string) ($data['currency'] ?? $fields['currency'] ?? ''),
            'category_id' => $data['category']['id'] ?? null,
            'tags' => $analysis['tags'] ?? [],
            'retailer_tag' => trim((string) ($data['retailer_tag'] ?? '')),
            'keywords' => $analysis['keywords'] ?? [],
            'attributes' => $analysis['attributes'] ?? [],
            'seo_title' => $analysis['seo_title'] ?? '',
            'seo_description' => $analysis['seo_description'] ?? '',
            'videos' => $this->videoUploadEntries($data),
            'video_media' => array_values(array_filter((array) ($data['video_media'] ?? []), 'is_array')),
            'video_mode' => $this->videoMode,
        ];

        // Last-chance category match for names typed while the store was unreachable.
        if (empty($payload['category_id']) && empty($data['category']['skipped'])) {
            $typed = trim((string) ($data['category']['name'] ?? ''));
            if ($typed !== '') {
                $audience = (string) ($data['audience']['value'] ?? Audience::UNKNOWN);
                $resolved = $this->categoryService->resolveTyped($typed, $audience);
                if ($resolved !== null && $resolved['confidence'] >= 0.55) {
                    $payload['category_id'] = $resolved['id'];
                    $data['category'] = $this->categoryRow($resolved, 'typed');
                } elseif ($this->categoryService->allowCreate()) {
                    $created = $this->categoryService->maybeCreate($typed);
                    if ($created !== null) {
                        $payload['category_id'] = (int) $created['id'];
                        $data['category'] = $this->categoryRow([
                            'id' => (int) $created['id'],
                            'name' => (string) $created['name'],
                            'label' => (string) $created['name'],
                            'path' => [(string) $created['name']],
                            'confidence' => 1.0,
                        ], 'created');
                    }
                }
            }
        }

        return $payload;
    }

    /**
     * Create a draft, or update the already-saved draft in place. Never creates a
     * second product for the same submission.
     */
    private function createProductAction(string $from, array $data, string $status): void
    {

        // Idempotent: an existing result is re-sent instead of creating another product.
        if (!empty($data['product'])) {
            $this->sendText($from, Messages::t('already_created'));
            $this->sendResult($from, $data, $data['product']);
            $this->deleteMediaFiles($data);
            $this->conversation->reset($from);

            return;
        }

        // A repeated tap of the same, still-current preview button after the
        // draft was saved must not run a second store write.
        if ($status === 'draft'
            && ($data['state'] ?? '') === Conversation::STATE_DRAFT_SAVED
            && !empty($data['draft_product'])) {
            $this->sendResult($from, $data, $data['draft_product']);
            $this->sendDraftActions($from, $data);

            return;
        }

        if (count($data['images']) === 0) {
            $this->sendText($from, Messages::t('missing_image'));

            return;
        }

        $draft = $data['draft_product'] ?? null;
        $isDraftStatus = $status === 'draft';

        $data['state'] = Conversation::STATE_CREATING;
        $data['creating_at'] = time();
        $data['last_action'] = $status;
        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t(
            ($isDraftStatus && is_array($draft)) ? 'updating_draft' : ($status === 'publish' ? 'creating_publish' : 'creating_draft')
        ));

        $payload = $this->productPayload($from, $data);

        $startedAt = microtime(true);

        try {
            if (is_array($draft) && (int) ($draft['id'] ?? 0) > 0) {
                $result = $this->products->updateProduct((int) $draft['id'], $payload, $status);
            } else {
                $result = $this->products->createProduct($payload, $data['images'], $status, (string) $data['submission_id']);
            }
        } catch (\Throwable $e) {
            $reason = $e->getMessage();
            $this->log->error('product_create_failed', [
                'corr' => Logger::correlationId($from),
                'status' => $status,
                'error' => $reason,
                'diagnostics' => $e instanceof WooRequestException ? $e->context() : [],
            ]);

            $data['state'] = is_array($draft) ? Conversation::STATE_DRAFT_SAVED : Conversation::STATE_PREVIEW_READY;
            $data['creating_at'] = 0;
            $this->conversation->save($from, $data);

            if (str_starts_with($reason, 'uncertain:')) {
                $this->sendText($from, Messages::t('create_uncertain'));
            } elseif (str_contains($reason, 'all image uploads failed')) {
                $this->sendText($from, Messages::t('upload_all_failed', [
                    'reason' => $this->trimReason($reason),
                ]));
            } else {
                $this->sendText($from, Messages::t('create_failed', ['reason' => $this->trimReason($reason)]));
                $this->sendText($from, Messages::t('retry_hint'));
            }

            return;
        }

        $reconciled = (bool) ($result['reconciled'] ?? false);
        $this->log->info('product_saved', [
            'corr' => Logger::correlationId($from),
            'product_id' => (int) ($result['id'] ?? 0),
            'status' => (string) ($result['status'] ?? $status),
            'action' => (is_array($draft) && (int) ($draft['id'] ?? 0) > 0) ? 'updated' : 'created',
            'reconciled' => $reconciled,
            'images' => count($data['images'] ?? []),
            'videos' => count($data['videos'] ?? []),
            'upload_failures' => (int) ($result['upload_failures'] ?? 0),
            'video_failures' => (int) ($result['video_failures'] ?? 0),
            'ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);
        if ($reconciled) {
            $this->log->warn('product_reconciled', [
                'corr' => Logger::correlationId($from),
                'product_id' => (int) ($result['id'] ?? 0),
                'status' => (string) ($result['status'] ?? $status),
            ]);
        }

        // Persist the verified result BEFORE messaging, so a WhatsApp send failure
        // can never cause a duplicate product on retry.
        $data['video_media'] = array_values(array_filter((array) ($result['video_media'] ?? []), 'is_array'));
        if ((int) ($result['video_failures'] ?? 0) > 0) {
            $this->log->warn('video_upload_failed', ['corr' => Logger::correlationId($from)]);
            $this->sendText($from, Messages::t('video_embed_failed'));
        }

        if ($status === 'publish') {
            $data['product'] = $result;
            $data['draft_product'] = null;
            $data['creating_at'] = 0;
            $this->conversation->save($from, $data);
            $this->sendResult($from, $data, $result);
            $this->deleteMediaFiles($data);
            $this->conversation->reset($from);

            return;
        }

        $data['draft_product'] = $result;
        $data['state'] = Conversation::STATE_DRAFT_SAVED;
        $data['creating_at'] = 0;
        $data['last_action'] = 'draft';
        $this->conversation->save($from, $data);

        $this->sendResult($from, $data, $result);
        $this->sendDraftActions($from, $data);
    }

    private function sendDraftActions(string $from, array $data): void
    {
        $epoch = (string) $data['epoch'];
        $version = (int) $data['version'];

        if ($this->enablePublish) {
            $this->sendButtons(
                $from,
                Messages::t('draft_saved_hint'),
                [
                    ['id' => "DRAFT_PUBLISH:{$epoch}:{$version}", 'title' => Messages::t('btn_publish_now')],
                    ['id' => "DRAFT_DONE:{$epoch}:{$version}", 'title' => Messages::t('btn_done')],
                ]
            );

            return;
        }

        $this->sendButtons(
            $from,
            Messages::t('draft_saved_hint_no_publish'),
            [
                ['id' => "DRAFT_DONE:{$epoch}:{$version}", 'title' => Messages::t('btn_done')],
            ]
        );
    }

    private function sendResult(string $from, array $data, array $result): void
    {
        $analysis = $data['analysis'] ?? [];
        $title = (string) ($data['fields']['title'] ?? $analysis['title'] ?? '');
        $status = (string) ($result['status'] ?? 'draft');

        if ($status === 'publish') {
            $link = trim((string) ($result['permalink'] ?? ''));
            if ($link === '') {
                $id = (int) ($result['id'] ?? 0);
                if ($id > 0) {
                    $link = rtrim($this->products->storeUrl(), '/') . '/?p=' . $id;
                }
            }
            $body = Messages::t('result_publish', [
                'title' => $title,
                'id' => $result['id'] ?? '?',
                'link' => $link !== '' ? $link : ($result['edit_link'] ?? '-'),
            ]);
        } else {
            $body = Messages::t('result_draft', [
                'title' => $title,
                'id' => $result['id'] ?? '?',
                'link' => $result['edit_link'] ?? '-',
            ]);
        }

        try {
            $this->sendText($from, $body);

            $warnings = [];
            $failed = (int) ($result['upload_failures'] ?? 0);
            if ($failed > 0) {
                $warnings[] = Messages::t('upload_partial', [
                    'failed' => $failed,
                    'total' => count($data['images']),
                    'unit' => Messages::plural(count($data['images']), ['image', 'images']),
                ]);
            }
            if (($data['category']['id'] ?? null) === null
                && empty($data['category']['skipped'])
                && trim((string) ($data['category']['name'] ?? '')) !== '') {
                $warnings[] = Messages::t('category_not_attached', [
                    'name' => $data['category']['name'],
                ]);
            }
            if (($data['currency_issue'] ?? '') === 'mismatch') {
                $warnings[] = Messages::t('currency_mismatch', [
                    'used' => (string) ($data['currency'] ?? '?'),
                    'store' => (string) ($data['store_currency'] ?? '?'),
                ]);
            }
            if ($warnings !== []) {
                $this->sendText($from, Messages::t('result_warnings', [
                    'warnings' => implode(PHP_EOL, $warnings),
                ]));
            }
        } catch (\Throwable $e) {
            // Result message failed but the product exists — state keeps the result
            // so RETRY re-sends this result instead of creating a duplicate.
            $this->log->error('result_send_failed', [
                'corr' => Logger::correlationId($from),
                'product_id' => $result['id'] ?? null,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function handleRetry(string $from, array $data): void
    {

        if ($this->cmsMode && ($data['last_action'] ?? '') === 'cms_handoff') {
            $this->handoffToCms($from, $data);

            return;
        }

        if (!empty($data['product'])) {
            $this->sendText($from, Messages::t('already_created'));
            $this->sendResult($from, $data, $data['product']);
            $this->deleteMediaFiles($data);
            $this->conversation->reset($from);

            return;
        }

        $state = (string) $data['state'];

        if ($state === Conversation::STATE_DRAFT_SAVED && !empty($data['draft_product'])) {
            $this->sendResult($from, $data, $data['draft_product']);
            $this->sendDraftActions($from, $data);

            return;
        }

        if ($state === Conversation::STATE_PREVIEW_READY || $state === Conversation::STATE_CREATING) {
            $this->createProductAction($from, $data, (string) ($data['last_action'] ?? 'draft'));

            return;
        }

        $this->sendText($from, Messages::t('action_not_allowed'));
    }

    // --------------------------------------------------------- draft-saved flow

    private function onDraftSavedText(string $from, array $data, string $upper): void
    {

        if (in_array($upper, self::PUBLISH_COMMANDS, true)) {
            $this->startPublish($from, $data);

            return;
        }
        if (in_array($upper, self::DONE_COMMANDS, true)) {
            $this->finishDraft($from);

            return;
        }
        if (in_array($upper, self::EDIT_COMMANDS, true)) {
            $this->startEditing($from, $data);

            return;
        }
        if (in_array($upper, self::DRAFT_COMMANDS, true)) {
            // The draft is already saved; report it instead of creating a duplicate.
            if (!empty($data['draft_product'])) {
                $this->sendResult($from, $data, $data['draft_product']);
                $this->sendDraftActions($from, $data);
            }

            return;
        }
        if (in_array($upper, self::CANCEL_COMMANDS, true)) {
            $this->cancel($from);

            return;
        }

        // Free text after a saved draft is a correction: resume editing.
        $data['text_lines'][] = '';
        $this->startEditing($from, $data);
        $this->sendText($from, Messages::t('draft_edit_hint'));
    }

    private function finishDraft(string $from): void
    {
        $this->deleteMediaFiles((array) $this->conversation->get($from));
        $this->conversation->reset($from);
        $this->sendText($from, Messages::t('draft_done'));
    }

    // ------------------------------------------------------------- interactive

    private function onInteractive(string $from, array $data, array $message): void
    {
        $id = (string) ($message['interactive']['button_reply']['id']
            ?? $message['interactive']['list_reply']['id']
            ?? '');

        if ($id === '') {
            return;
        }

        // Resume parked job if sender is idle/free.
        $resumed = $this->maybeResumeParkedJob($from, $data, $id);
        if (is_array($resumed)) {
            $data = $resumed;
        }

        $this->recoverStaleState($from, $data);

        if ($id === 'SKIP_RETAILER_TAG' || str_starts_with($id, 'ACT:SKIP_RETAILER_TAG:')) {
            if (($data['state'] ?? '') === Conversation::STATE_CLARIFYING) {
                $questions = $data['pending_questions'] ?? [];
                $first = is_array($questions[0] ?? null) ? $questions[0] : [];
                if (($first['field'] ?? '') === 'retailer_tag') {
                    $data['retailer_tag'] = '';
                    $data['retailer_tag_skipped'] = true;
                    array_shift($questions);
                    $data['pending_questions'] = $questions;
                    $this->conversation->save($from, $data);
                    if ($questions !== []) {
                        $this->sendClarifyQuestions($from, $data);
                        return;
                    }
                    $this->validateAndPreview($from, $data);
                    return;
                }
            }
            $this->sendText($from, Messages::t('action_not_allowed'));
            return;
        }

        if ($this->ingestionEnabled) {
            if ($id === 'RETRY' || str_starts_with($id, 'ACT:RETRY:')) {
                $this->processIngestion($from);

                return;
            }
            $parts = explode(':', $id);
            $action = $parts[0] === 'ACT' ? ($parts[1] ?? '') : $parts[0];
            $blockedActions = array_merge(self::DRAFT_COMMANDS, self::PUBLISH_COMMANDS, self::CANCEL_COMMANDS);
            if (in_array(strtoupper($action), $blockedActions, true)
                || str_starts_with($id, 'DRAFT_PUBLISH:')
                || str_starts_with($id, 'PUB_CONFIRM:')) {
                $this->sendText($from, Messages::t('action_not_allowed'));

                return;
            }
        }

        if (str_starts_with($id, 'wa_cat')) {
            $this->onCategoryListReply($from, $data, $id);

            return;
        }

        // Legacy button ids from older bot versions.
        $legacy = [
            'YES' => 'ANALYZE',
            'CREATE_DRAFT' => 'ACT:DRAFT',
            'EDIT' => 'ACT:EDIT',
            'CANCEL' => 'ACT:CANCEL',
        ];

        switch ($id) {
            case 'ANALYZE':
                // The same button stays visible for the whole collection window,
                // so a tap can arrive while the quiet-period analyser already
                // started. That is not an error: ignore it and let the running
                // analysis finish. Only start a new run from collecting.
                if (($data['state'] ?? '') === Conversation::STATE_ANALYZING) {
                    return;
                }
                if (($data['state'] ?? '') !== Conversation::STATE_COLLECTING) {
                    return;
                }
                $data['auto_analyze_at'] = 0;
                $this->conversation->save($from, $data);
                $this->runAnalysis($from, true);

                return;

            case 'START_OVER':
                $this->sendText($from, Messages::t('start_discarded'));
                $this->beginSubmission($from);

                return;

            case 'KEEP_GOING':
                $data['start_pending'] = false;
                $this->conversation->save($from, $data);
                $this->resumeContext($from, $data);

                return;

            case 'PUB_BACK':
                $this->sendText($from, Messages::t('publish_back'));
                if (($data['state'] ?? '') === Conversation::STATE_DRAFT_SAVED) {
                    $this->sendDraftActions($from, $data);
                } else {
                    $this->sendActions($from, $data);
                }

                return;
        }

        if (str_starts_with($id, 'PUB_CONFIRM:')) {
            $parts = explode(':', $id);
            if (!$this->stateMatches($data, $parts[1] ?? '', (int) ($parts[2] ?? 0))) {
                $this->stalePreview($from, $data);

                return;
            }
            if (!$this->enablePublish) {
                $this->sendText($from, Messages::t('publish_disabled'));
                $this->sendActions($from, $data);

                return;
            }
            $this->createProductAction($from, $data, 'publish');

            return;
        }

        if (str_starts_with($id, 'DRAFT_PUBLISH:')) {
            $parts = explode(':', $id);
            if (!$this->stateMatches($data, $parts[1] ?? '', (int) ($parts[2] ?? 0))) {
                $this->stalePreview($from, $data);

                return;
            }
            $this->startPublish($from, $data);

            return;
        }

        if (str_starts_with($id, 'DRAFT_DONE:')) {
            $parts = explode(':', $id);
            if (!$this->stateMatches($data, $parts[1] ?? '', (int) ($parts[2] ?? 0))) {
                $this->stalePreview($from, $data);

                return;
            }
            $this->finishDraft($from);

            return;
        }

        if (str_starts_with($id, 'ACT:')) {
            $parts = explode(':', $id);
            $action = $parts[1] ?? '';
            if (!$this->stateMatches($data, $parts[2] ?? '', (int) ($parts[3] ?? 0))) {
                $this->stalePreview($from, $data);

                return;
            }

            if (!empty($data['cms_error']) && in_array($action, ['DRAFT', 'PUBLISH'], true)) {
                $this->sendText($from, Messages::t('cms_retry_only'));
                $this->sendCmsFailureActions($from, $data);

                return;
            }

            switch ($action) {
                case 'DRAFT':
                    $this->createProductAction($from, $data, 'draft');

                    return;
                case 'PUBLISH':
                    $this->startPublish($from, $data);

                    return;
                case 'RETRY':
                    $this->handleRetry($from, $data);

                    return;
                case 'EDIT':
                    $this->startEditing($from, $data);

                    return;
                case 'CANCEL':
                    $this->cancel($from);

                    return;
            }
        }

        if (isset($legacy[$id])) {
            $this->onInteractive($from, $data, ['interactive' => ['button_reply' => ['id' => $legacy[$id]]]]);

            return;
        }

        $this->sendText($from, Messages::t('action_not_allowed'));
    }

    /** True when the button belongs to the current preview or saved draft. */
    private function stateMatches(array $data, string $epoch, int $version): bool
    {
        $state = (string) ($data['state'] ?? '');
        if (!in_array($state, [Conversation::STATE_PREVIEW_READY, Conversation::STATE_DRAFT_SAVED], true)) {
            return false;
        }

        return (string) ($data['epoch'] ?? '') === $epoch
            && (int) ($data['version'] ?? 0) === $version;
    }

    private function stalePreview(string $from, array $data): void
    {
        $this->sendText($from, Messages::t('stale_action'));
        if (!empty($data['cms_error'])) {
            $this->sendCmsFailureActions($from, $data);

            return;
        }
        if (($data['state'] ?? '') === Conversation::STATE_PREVIEW_READY) {
            $this->sendText($from, $this->previewText($data));
            $this->sendActions($from, $data);
        } elseif (($data['state'] ?? '') === Conversation::STATE_DRAFT_SAVED && !empty($data['draft_product'])) {
            $this->sendResult($from, $data, $data['draft_product']);
            $this->sendDraftActions($from, $data);
        } else {
            $this->resumeContext($from, $data);
        }
    }

    private function resumeContext(string $from, array $data): void
    {
        switch (($data['state'] ?? '')) {
            case Conversation::STATE_PREVIEW_READY:
                if (!empty($data['cms_error'])) {
                    $this->sendText($from, Messages::t('cms_retry_only'));
                    $this->sendCmsFailureActions($from, $data);

                    return;
                }
                $this->sendText($from, $this->previewText($data));
                $this->sendActions($from, $data);
                return;
            case Conversation::STATE_COLLECTING:
                $this->sendButtons($from, Messages::t('collecting_hint'), [
                    ['id' => 'ANALYZE', 'title' => Messages::t('btn_analyze_now')],
                ]);
                return;
            case Conversation::STATE_CLARIFYING:
                $this->sendClarifyQuestions($from, $data);
                return;
            case Conversation::STATE_EDITING:
                $this->sendText($from, Messages::t('editing_prompt'));
                return;
            case Conversation::STATE_DRAFT_SAVED:
                if (!empty($data['draft_product'])) {
                    $this->sendResult($from, $data, $data['draft_product']);
                    $this->sendDraftActions($from, $data);
                } else {
                    $this->sendText($from, Messages::t('idle_nudge'));
                }
                return;
            case Conversation::STATE_LANG_SELECT:
                $this->beginSubmission($from);
                return;
            default:
                $this->sendText($from, Messages::t('idle_nudge'));
        }
    }

    // ------------------------------------------------------------------ misc

    private function cancel(string $from): void
    {
        $data = $this->conversation->get($from);
        $draftId = (int) ($data['draft_product']['id'] ?? 0);
        $ref = $this->submissionRef($data);
        $this->deleteMediaFiles((array) $data);
        $this->conversation->reset($from);
        // Also cancel parked/awaiting background job for same ref if present.
        if ($ref !== '') {
            $job = $this->store->get('job:' . $ref);
            if (is_array($job) && ($job['from'] ?? '') === $from && in_array((string)($job['kind'] ?? ''), ['awaiting_input','analyze'], true)) {
                $this->deleteMediaFiles((array) ($job['data'] ?? []));
                $this->store->delete('job:' . $ref);
            }
        }

        if ($draftId > 0) {
            // Never delete store data: the draft stays in WooCommerce.
            $this->sendText($from, Messages::t('cancel_with_draft', ['id' => $draftId]));
        } else {
            $this->sendText($from, Messages::t('cancel_done'));
        }
    }

    private function applyAudience(string $from, array $data, string $value): void
    {
        $normalized = Audience::normalize($value);
        $data['audience'] = [
            'value' => $normalized,
            'source' => 'user',
            'confidence' => 1.0,
        ];
        if (!empty($data['analysis'])) {
            $data['analysis']['audience'] = $normalized;
            $data['analysis']['audience_confidence'] = 1.0;
        }
        $this->conversation->save($from, $data);
        $this->sendText($from, Messages::t('audience_set', [
            'value' => Audience::label($normalized),
        ]));

        if (($data['state'] ?? '') === Conversation::STATE_PREVIEW_READY) {
            $this->buildPreview($from, $data);
        } elseif (($data['state'] ?? '') === Conversation::STATE_DRAFT_SAVED) {
            $this->sendDraftActions($from, $data);
        }
    }

    /** Absorb labelled fields (Title:, MRP:, Sale price:, AUDIENCE:, ...) from free text. */
    private function absorbText(array $data, string $text): array
    {
        // Field labels arrive one per line, often as a single pasted block.
        // Anchoring to the whole message meant "MRP: ₹4,499" on line 12 was
        // never seen, and the price fell through to the first number in the
        // prose ("16 million colours" -> ₹16).
        $lines = preg_split('/\R/u', $text) ?: [];
        $count = count($lines);
        $consumed = [];

        for ($i = 0; $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^(?:product\s+)?(?:title|name)\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $data['fields']['title'] = trim($m[1]);
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:short\s+description|summary)\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $start = $i;
                $data['fields']['short_description'] = $this->absorbContinuation($lines, $i, trim($m[1]));
                $this->markConsumed($consumed, $start, $i);
                continue;
            }

            if (preg_match('/^(?:product\s+)?desc(?:ription)?\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $start = $i;
                $data['fields']['description'] = $this->absorbContinuation($lines, $i, trim($m[1]));
                $this->markConsumed($consumed, $start, $i);
                continue;
            }

            if (preg_match('/^(?:retailer\s*)?tags?\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $m[1]));
                $data['retailer_tag'] = in_array(mb_strtoupper($value, 'UTF-8'), ['SKIP', 'NONE', 'NO', '-'], true) ? '' : $value;
                $data['retailer_tag_skipped'] = $data['retailer_tag'] === '';
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:product\s+)?cat(?:egory)?\s*[:\-]\s*(.+)$/iu', $line, $m)) {
                $data['fields']['category'] = $this->normalisePathSeparators(trim($m[1]));
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:audience|gender)\s*[:\-]?\s*(.+)$/iu', $line, $m)) {
                $data['audience'] = [
                    'value' => Audience::normalize(trim($m[1])),
                    'source' => 'user',
                    'confidence' => 1.0,
                ];
                $consumed[$i] = true;
                continue;
            }

            $metrics = PriceNormalizer::extractMetrics($line);
            $mrpInfo = PriceNormalizer::extractMrp($line, true, false);
            if (($metrics !== [] && preg_match('/\b(?:mrp|sale|cost|price|rate)\b/iu', $line) === 1)
                || $mrpInfo['mrp'] !== ''
                || $mrpInfo['sale_price'] !== ''
                || $mrpInfo['conflicts'] !== []) {
                foreach ($metrics as $field => $value) {
                    if ($field === 'currency') {
                        $data['fields']['currency'] = $value;
                        $data['currency'] = $value;
                        continue;
                    }
                    if ($field === 'mrp') {
                        $data['fields']['mrp'] = $value;
                        $data['fields']['price'] = $value;
                        continue;
                    }
                    if ($field === 'margin') {
                        continue;
                    }
                    $data['fields'][$field] = $value;
                }
                if ($mrpInfo['mrp'] !== '') {
                    $data['fields']['mrp'] = $mrpInfo['mrp'];
                    $data['fields']['price'] = $mrpInfo['mrp'];
                }
                if ($mrpInfo['sale_price'] !== '') {
                    $data['fields']['sale_price'] = $mrpInfo['sale_price'];
                }
                if ($mrpInfo['source'] !== 'none') {
                    $data['mrp_fetch_source'] = $mrpInfo['source'];
                }
                if ($mrpInfo['conflicts'] !== []) {
                    $data['mrp_fetch_conflicts'] = array_values(array_unique(array_merge(
                        $data['mrp_fetch_conflicts'] ?? [],
                        $mrpInfo['conflicts']
                    )));
                }
                if ($mrpInfo['currency'] !== '') {
                    $data['fields']['currency'] = $mrpInfo['currency'];
                    $data['currency'] = $mrpInfo['currency'];
                }
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:sale\s*price|discounted\s*price|offer\s*price)\s*[:\-]?\s*(.+)$/iu', $line, $m)) {
                $parsed = PriceNormalizer::parse(trim($m[1]), true);
                if ($parsed !== null) {
                    $data['fields']['sale_price'] = $parsed['amount'];
                    if ($parsed['currency'] !== '') {
                        $data['fields']['currency'] = $parsed['currency'];
                        $data['currency'] = $parsed['currency'];
                    }
                }
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:cost(?:\s*price)?|purchase\s*price|dealer\s*price|buying\s*price|wholesale\s*price)\s*[:\-]?\s*(.+)$/iu', $line, $m)) {
                $parsed = PriceNormalizer::parse(trim($m[1]), true);
                if ($parsed !== null) {
                    $data['fields']['cost_price'] = $parsed['amount'];
                    if ($parsed['currency'] !== '') {
                        $data['fields']['currency'] = $parsed['currency'];
                        $data['currency'] = $parsed['currency'];
                    }
                }
                $consumed[$i] = true;
                continue;
            }

            if (preg_match('/^(?:mrp|price|rate|amount|selling\s*price)\s*[:\-]?\s*(.+)$/iu', $line, $m)) {
                $parsed = PriceNormalizer::parse(trim($m[1]), true);
                if ($parsed !== null) {
                    $data['fields']['mrp'] = $parsed['amount'];
                    $data['fields']['price'] = $parsed['amount'];
                    if ($parsed['currency'] !== '') {
                        $data['fields']['currency'] = $parsed['currency'];
                        $data['currency'] = $parsed['currency'];
                    }
                }
                $consumed[$i] = true;
                continue;
            }

            // Only a line that actually carries a currency marker may set the
            // price. A bullet such as "- 16 million RGB colours" cannot.
            if (preg_match('/[₹$€£]|\b(?:inr|rs\.?|usd|eur|gbp)\b/iu', $line)
                && empty($data['fields']['mrp'])) {
                $parsed = PriceNormalizer::parse($line, false);
                if ($parsed !== null) {
                    $data['fields']['mrp'] = $parsed['amount'];
                    $data['fields']['price'] = $parsed['amount'];
                    $data['fields']['currency'] = $parsed['currency'];
                    $data['currency'] = $parsed['currency'];
                    $consumed[$i] = true;
                }
            }
        }

        // Product copy pasted as one block (headline, paragraphs, bullets) has
        // no field labels. Keep it verbatim as the description instead of
        // letting the model compress it to a couple of sentences.
        if (empty($data['fields']['description'])) {
            [$heading, $pasted] = $this->pastedDescription($lines, $consumed);
            if ($pasted !== null) {
                $data['fields']['description'] = $pasted;
                if ($heading !== null && empty($data['fields']['title'])) {
                    $data['fields']['title'] = $heading;
                }
            }
        }

        // A user-supplied value is no longer an AI suggestion / missing field.
        if (!empty($data['analysis'])) {
            foreach (['title', 'description', 'short_description', 'category'] as $f) {
                if (isset($data['fields'][$f]) && $data['fields'][$f] !== '') {
                    $data['analysis']['generated_fields'] = array_values(
                        array_diff($data['analysis']['generated_fields'] ?? [], [$f])
                    );
                    $data['analysis']['missing_info'] = array_values(
                        array_diff($data['analysis']['missing_info'] ?? [], [$f])
                    );
                }
            }
        }

        return $data;
    }

    /**
     * Collect the wrapped lines that belong to a description-style field.
     * Stops at a blank line or at the next "Label:" line so a following
     * "MRP:" or "Key Features:" block is not swallowed.
     *
     * @param array<int, string> $lines
     */
    private function absorbContinuation(array $lines, int &$i, string $first): string
    {
        $parts = [$first];
        $count = count($lines);

        for ($j = $i + 1; $j < $count; $j++) {
            $next = trim($lines[$j]);
            if ($next === '' || $this->looksLikeFieldLabel($next)) {
                break;
            }
            $parts[] = $next;
            $i = $j;
        }

        return trim(implode(' ', array_filter($parts, static fn (string $part): bool => $part !== '')));
    }

    /**
     * Mark a label and the continuation lines it swallowed as consumed.
     *
     * @param array<int, bool> $consumed
     */
    private function markConsumed(array &$consumed, int $from, int $to): void
    {
        for ($k = $from; $k <= $to; $k++) {
            $consumed[$k] = true;
        }
    }

    /**
     * Detect a pasted block of product copy: a markdown headline (optional)
     * followed by several prose/bullet lines. Returns [headline, body].
     *
     * @param array<int, string> $lines
     * @param array<int, bool> $consumed
     * @return array{0: string|null, 1: string|null}
     */
    private function pastedDescription(array $lines, array $consumed): array
    {
        $body = [];
        $heading = null;

        foreach ($lines as $i => $line) {
            if (isset($consumed[$i])) {
                continue;
            }
            $trim = trim($line);
            if ($trim === '') {
                // Keep the blank line that separates two paragraphs, but never
                // let leading, trailing or repeated blanks pile up.
                if ($body !== [] && end($body) !== '') {
                    $body[] = '';
                }
                continue;
            }
            if ($heading === null && $body === [] && preg_match('/^#{1,6}\s+(.+)$/u', $trim, $m)) {
                $heading = trim($m[1]);
                continue;
            }
            $body[] = $trim;
        }

        while ($body !== [] && end($body) === '') {
            array_pop($body);
        }

        $filled = array_values(array_filter($body, static fn (string $line): bool => $line !== ''));

        if (count($filled) < 2) {
            return [null, null];
        }

        $text = implode("\n", $body);
        if (mb_strlen($text) < 180) {
            return [null, null];
        }

        $longLines = 0;
        foreach ($filled as $line) {
            if (mb_strlen($line) >= 40) {
                $longLines++;
            }
        }

        return $longLines >= 2 ? [$heading, $text] : [null, null];
    }

    private function looksLikeFieldLabel(string $line): bool
    {
        return preg_match(
            '/^(?:product\s+)?(?:title|name|desc(?:ription)?|short\s+description|summary|cat(?:egory)?|audience|gender|mrp|price|rate|cost(?:\s*price)?|purchase\s*price|dealer\s*price|buying\s*price|wholesale\s*price|amount|selling\s*price|sale(?:\s*price)?|discounted\s*price|offer\s*price|margin|discount|brand|sku|colou?r|(?:retailer\s*)?tags?|key\s+features|features|tagline)\s*[:\-]/iu',
            $line
        ) === 1;
    }

    /** "Home & Living → Lighting → Smart Lamps" -> "Home & Living > Lighting > Smart Lamps". */
    private function normalisePathSeparators(string $path): string
    {
        return trim((string) preg_replace('/\s*(?:→|›|»|->)\s*/u', ' > ', $path));
    }

    private function trimReason(string $reason): string
    {
        $reason = (string) preg_replace('/\s+/', ' ', $reason);

        return mb_strlen($reason) > 160 ? mb_substr($reason, 0, 157) . '...' : $reason;
    }

    private function wrap(string $text, int $width): string
    {
        $result = '';
        foreach (explode("\n", $text) as $line) {
            $result .= wordwrap($line, $width, PHP_EOL, true) . PHP_EOL;
        }

        return rtrim($result);
    }

    private function sendText(string $to, string $text): void
    {
        $this->whatsapp->sendText($to, $text);
    }

    private function sendButtons(string $to, string $body, array $buttons): void
    {
        try {
            $this->whatsapp->sendButtons($to, $body, $buttons);
        } catch (\Throwable $e) {
            $this->log->warn('buttons_send_failed', [
                'corr' => Logger::correlationId($to),
                'error' => $e->getMessage(),
            ]);
            $this->whatsapp->sendText($to, $body);
        }
    }

    private function maybePrune(): void
    {
        $marker = $this->store->get('~prune');
        if (!empty($marker['at']) && time() - (int) $marker['at'] < 3600) {
            return;
        }
        $this->store->set('~prune', ['at' => time()]);
        $this->store->pruneOlderThan(48 * 3600);
    }

    /**
     * Resume the oldest parked job awaiting user input when sender is free.
     * Returns loaded session data when resumed, else null.
     */
    private function maybeResumeParkedJob(string $from, array $session, string $text): ?array
    {
        $upper = mb_strtoupper(trim($text), 'UTF-8');
        if (in_array($upper, ['START', 'HELP', 'STATUS', 'CANCEL', 'RESET', 'START OVER', 'STARTOVER'], true)) {
            return null;
        }
        $state = (string) ($session['state'] ?? Conversation::STATE_IDLE);
        $hasDraft = !empty($session['images']) || !empty($session['video_clips']) || !empty(trim((string) ($session['raw_text'] ?? ''))) || !empty($session['text_lines']);
        if ($hasDraft) {
            return null;
        }
        if (!in_array($state, [Conversation::STATE_IDLE, Conversation::STATE_COLLECTING, Conversation::STATE_LANG_SELECT], true)) {
            return null;
        }
        $jobs = $this->store->allJobs();
        usort($jobs, static fn(array $a, array $b): int => ((int)($a['created_at'] ?? 0)) <=> ((int)($b['created_at'] ?? 0)));
        foreach ($jobs as $job) {
            if (($job['kind'] ?? '') !== 'awaiting_input' || ($job['from'] ?? '') !== $from) {
                continue;
            }
            $ref = (string) ($job['ref'] ?? '');
            $data = is_array($job['data'] ?? null) ? $job['data'] : null;
            if ($ref === '' || $data === null) continue;
            $data['ref'] = $ref;
            $data['submission_id'] = $ref;
            $this->conversation->save($from, $data);
            $this->store->delete('job:' . $ref);
            $this->log->info('job_resumed', ['ref' => $ref, 'from' => $from]);
            return $data;
        }
        return null;
    }

    private function gcAbandonedSubmissions(): void
    {
        $now = time();
        $ttl = $this->mediaTtlSeconds;
        foreach ($this->store->allJobs() as $job) {
            $ref = (string) ($job['ref'] ?? '');
            $kind = (string) ($job['kind'] ?? '');
            if ($ref === '') continue;
            $updated = (int) ($job['updated_at'] ?? $job['created_at'] ?? 0);
            $age = $updated > 0 ? ($now - $updated) : 0;
            if ($age < $ttl) continue;
            if (!in_array($kind, ['awaiting_input', 'analyze', 'ingest'], true)) continue;
            $claim = 'job:' . $ref;
            if (!$this->store->claim($claim, 30)) {
                continue;
            }
            try {
                $fresh = $this->store->get('job:' . $ref);
                if (!is_array($fresh)) { continue; }
                $freshUpdated = (int) ($fresh['updated_at'] ?? $fresh['created_at'] ?? 0);
                if ($freshUpdated > 0 && ($now - $freshUpdated) < $ttl) { continue; }
                $this->deleteMediaFiles($fresh['data'] ?? []);
                $this->store->delete('job:' . $ref);
                $this->log->info('submission_gc', ['ref' => $ref, 'kind' => (string)($fresh['kind'] ?? '')]);
            } finally {
                $this->store->releaseClaim($claim);
            }
        }
        $dir = $this->store->basePath() . '/media';
        if (!is_dir($dir)) return;
        $entries = @scandir($dir) ?: [];
        $activeRefs = [];
        foreach ($this->store->allJobs() as $job) {
            $r = (string) ($job['ref'] ?? '');
            if ($r !== '') $activeRefs[$r] = true;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            if (!is_dir($path)) continue;
            if (isset($activeRefs[$entry])) continue;
            $mtime = (int) (@filemtime($path) ?: 0);
            if ($mtime > 0 && ($now - $mtime) < $ttl) continue;
            $this->deleteDirectory($path);
            $this->log->info('media_gc_orphan', ['ref' => $entry]);
        }
    }
}
