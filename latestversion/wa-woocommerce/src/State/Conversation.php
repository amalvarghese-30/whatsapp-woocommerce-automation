<?php

declare(strict_types=1);

namespace App\State;

/**
 * Durable per-sender submission state.
 *
 * State machine:
 *   idle → collecting → (analyzing) → clarifying | preview_ready
 *   preview_ready → editing → preview_ready
 *   preview_ready → creating → done (store reset)
 *
 * STATE_LANG_SELECT is retained only to migrate sessions created before the
 * bot went English-only; nothing enters it any more.
 */
class Conversation
{
    public const STATE_IDLE = 'idle';
    public const STATE_LANG_SELECT = 'lang_select';
    public const STATE_COLLECTING = 'collecting';
    public const STATE_ANALYZING = 'analyzing';
    public const STATE_CLARIFYING = 'clarifying';
    public const STATE_PREVIEW_READY = 'preview_ready';
    public const STATE_EDITING = 'editing';
    public const STATE_CREATING = 'creating';
    public const STATE_DRAFT_SAVED = 'draft_saved';
    public const STATE_INGESTING = 'ingesting';

    /** Fields the user may supply as text (AI fills the rest). */
    public const USER_FIELDS = ['title', 'description', 'short_description', 'price', 'mrp', 'sale_price', 'currency', 'category', 'brand'];

    private JsonStore $store;
    private int $sessionTtlSeconds;

    public function __construct(JsonStore $store, int $sessionTtlSeconds = 86400)
    {
        $this->store = $store;
        $this->sessionTtlSeconds = $sessionTtlSeconds;
    }

    public function get(string $from): array
    {
        $data = $this->store->get($from);
        if ($data === null) {
            return $this->fresh();
        }

        $expiresAt = (int) ($data['expires_at'] ?? 0);
        if ($expiresAt > 0 && time() > $expiresAt && ($data['state'] ?? self::STATE_IDLE) !== self::STATE_IDLE) {
            $data = $this->fresh();
            $data['expired'] = true;
        }

        $data += $this->fresh();

        return $data;
    }

    public function save(string $from, array $data): void
    {
        // Stored so the cron/tick worker can address the sender without knowing
        // the hashed file name.
        $data['from'] = $from;
        $data['updated_at'] = time();
        if (($data['expires_at'] ?? 0) === 0) {
            $data['expires_at'] = time() + $this->sessionTtlSeconds;
        }
        $this->store->set($from, $data);
    }

    public function reset(string $from): void
    {
        $this->store->delete($from);
    }

    public function fresh(): array
    {
        return [
            'state' => self::STATE_IDLE,
            'submission_id' => '',
            'epoch' => '',
            'version' => 0,
            'start_pending' => false,
            'pending_media' => [],
            'cms_media_done' => [],
            'images' => [],
            'image_hashes' => [],
            'videos' => [],
            'video_hashes' => [],
            'video_frames' => [],
            'text_lines' => [],
            'fields' => [],
            'analysis' => null,
            'audience' => ['value' => 'unknown', 'source' => 'none', 'confidence' => 0.0],
            'category' => ['id' => null, 'name' => '', 'label' => '', 'path' => [], 'confidence' => 0.0, 'source' => ''],
            'retailer_tag' => '',
            'retailer_tag_skipped' => false,
            'pending_questions' => [],
            'product' => null,
            'draft_product' => null,
            'ingestion' => null,
            'currency' => '',
            'store_currency' => '',
            'currency_checked' => false,
            'last_action' => '',
            'acked' => false,
            'ack_pending' => false,
            'ack_due_at' => 0,
            'processing_notice_at' => 0,
            'last_ack_media' => -1,
            'last_activity_at' => 0,
            'collect_seq' => 0,
            'analyzed_seq' => 0,
            'analysis_seq' => 0,
            'analyzed_lines' => 0,
            'auto_analyze_at' => 0,
            'analyzing_at' => 0,
            'creating_at' => 0,
            'created_at' => 0,
            'updated_at' => 0,
            'expires_at' => 0,
        ];
    }

    /** True when the submission holds user work that a fresh START would destroy. */
    public function hasMeaningfulWork(array $data): bool
    {
        // A saved draft already exists in WooCommerce; starting another product
        // does not destroy it, so it must not trigger the discard warning.
        if (($data['state'] ?? self::STATE_IDLE) === self::STATE_DRAFT_SAVED) {
            return false;
        }
        if (!empty($data['images']) || !empty($data['videos'])) {
            return true;
        }
        foreach ($data['text_lines'] ?? [] as $line) {
            if (trim((string) $line) !== '') {
                return true;
            }
        }

        return false;
    }
}
