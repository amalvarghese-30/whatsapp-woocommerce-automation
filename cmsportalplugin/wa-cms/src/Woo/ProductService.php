<?php

declare(strict_types=1);

namespace App\Woo;

use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\GuzzleException;

/**
 * WooCommerce product + category operations over the WC REST API (Basic auth)
 * and WordPress media uploads via Application Password.
 *
 * Idempotency: every product is stamped with a _wa_submission_id meta key so an
 * uncertain (timeout / connection drop / 5xx) create can be reconciled instead
 * of blindly retried.
 *
 * Product requests always carry a `_fields` list that omits `related_ids`:
 * computing that one field has crashed some stores' product responses (500
 * after the write succeeded), and the bot never needs it.
 *
 * REST routing: some hosts (notably LiteSpeed installs with a subdirectory
 * WordPress) do not honour /wp-json/ rewrites. WOOREST_REST_STYLE=auto tries
 * the pretty route first and permanently falls back to index.php?rest_route=.
 */
class ProductService
{
    private const SUBMISSION_META_KEY = '_wa_submission_id';
    private const RETAILER_TAG_META_KEY = '_wa_retailer_tag';
    private const VALID_STATUSES = ['draft', 'publish', 'pending', 'private'];
    private const PRODUCT_FIELDS = 'id,status,permalink,images,meta_data,categories,name';
    private const LOOKUP_FIELDS = 'id,status,permalink,meta_data,date_created';

    private Http $http;
    private string $url;
    private string $key;
    private string $secret;
    private string $wpUser;
    private string $wpAppPassword;
    private string $restStyle;
    private bool $useRestRoute = false;
    private ?string $storeCurrency = null;

    public function __construct(
        string $url,
        string $key,
        string $secret,
        string $wpUser = '',
        string $wpAppPassword = '',
        string $restStyle = 'auto'
    ) {
        $this->url = rtrim($url, '/');
        $this->key = $key;
        $this->secret = $secret;
        $this->wpUser = $wpUser;
        $this->wpAppPassword = $wpAppPassword;
        $this->restStyle = in_array($restStyle, ['auto', 'pretty', 'rest_route'], true) ? $restStyle : 'auto';
        $this->useRestRoute = $this->restStyle === 'rest_route';
        $this->http = new Http(['timeout' => 60, 'connect_timeout' => 15]);
    }

    /**
     * Create (or reconcile) a WooCommerce product.
     *
     * @param array<int, array{name: string, mime: string, base64: string}> $images first image becomes the featured image
     * @param string $status 'draft' | 'publish'
     * @return array{id: int, status: string, permalink: ?string, edit_link: string, media_ids: array<int>, upload_failures: int, reconciled: bool, video_media: array<int, array{id: int, url: string}>, video_failures: int}
     * @throws \RuntimeException when creation definitively failed
     */
    public function createProduct(array $data, array $images, string $status = 'draft', string $submissionId = ''): array
    {
        $status = $this->safeStatus($status);

        // Idempotency guard: if this submission already produced a product, reuse it.
        if ($submissionId !== '') {
            $existing = $this->findBySubmissionId($submissionId, (string) ($data['title'] ?? ''));
            if ($existing !== null) {
                return $existing + ['reconciled' => true];
            }
        }

        $mediaIds = [];
        if (!empty($data['image_ids'])) {
            $mediaIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $data['image_ids']),
                static fn (int $mediaId): bool => $mediaId > 0
            )));
        }
        $failures = 0;
        $lastUploadError = '';
        if ($mediaIds === []) {
            foreach ($images as $image) {
                try {
                    $base64 = (string) ($image['base64'] ?? '');
                    $file = (string) ($image['file'] ?? $image['path'] ?? '');
                    if ($base64 === '' && $file !== '' && is_file($file)) {
                        $bytes = @file_get_contents($file);
                        $base64 = $bytes === false ? '' : base64_encode($bytes);
                    }
                    $mediaIds[] = $this->uploadMedia(
                        (string) ($image['name'] ?? 'product.jpg'),
                        (string) ($image['mime'] ?? 'image/jpeg'),
                        $base64
                    )['id'];
                } catch (\Throwable $e) {
                    $failures++;
                    $lastUploadError = $e->getMessage();
                }
            }

            if ($images !== [] && $mediaIds === []) {
                throw new \RuntimeException('all image uploads failed: ' . $this->short($lastUploadError));
            }
        }

        [$videoMedia, $videoFailures] = $this->videoMedia($data);
        $mode = $this->videoMode($data);

        $payload = $this->buildPayload($data, $status);
        if ($mode === 'description') {
            $payload = $this->applyVideoEmbeds($payload, $videoMedia);
        }
        $payload['images'] = array_map(static fn (int $id) => ['id' => $id], $mediaIds);
        $payload['meta_data'] = [
            ['key' => '_wa_ai_keywords', 'value' => implode(', ', $data['keywords'] ?? [])],
            ['key' => '_wa_ai_seo_title', 'value' => $data['seo_title'] ?? ''],
            ['key' => '_wa_ai_seo_description', 'value' => $data['seo_description'] ?? ''],
            ['key' => self::RETAILER_TAG_META_KEY, 'value' => trim((string) ($data['retailer_tag'] ?? ''))],
        ];

        $galleryMeta = $this->videoGalleryMeta($videoMedia);
        if ($galleryMeta !== null) {
            $payload['meta_data'][] = $galleryMeta;
        }

        if ($submissionId !== '') {
            $payload['meta_data'][] = ['key' => self::SUBMISSION_META_KEY, 'value' => $submissionId];
        }

        try {
            $product = $this->wcRequest('POST', 'products', [
                'json' => $payload,
                'query' => ['_fields' => self::PRODUCT_FIELDS],
            ]);
        } catch (\Throwable $e) {
            // An uncertain outcome (timeout / connection drop / 5xx) may still
            // have been written by the store. Reconcile instead of retrying.
            if ($submissionId !== '' && $this->isUncertain($e)) {
                $reconciled = $this->findBySubmissionId($submissionId, (string) ($data['title'] ?? ''));
                if ($reconciled !== null) {
                    return $reconciled + [
                        'reconciled' => true,
                        'upload_failures' => $failures,
                        'video_media' => $videoMedia,
                        'video_failures' => $videoFailures,
                    ];
                }
                throw new \RuntimeException('uncertain: ' . $this->short($e->getMessage()), 0, $e);
            }
            throw $e;
        }

        if (!isset($product['id'])) {
            throw new \RuntimeException('store returned no product id: ' . $this->short(json_encode($product) ?: ''));
        }

        return [
            'id' => (int) $product['id'],
            'status' => (string) ($product['status'] ?? $status),
            'permalink' => $this->permalinkFor($product, $status),
            'edit_link' => $this->editLink((int) $product['id']),
            'media_ids' => $mediaIds,
            'upload_failures' => $failures,
            'reconciled' => false,
            'video_media' => $videoMedia,
            'video_failures' => $videoFailures,
        ];
    }

    /**
     * Guarantee a customer-facing URL for published products.
     *
     * WooCommerce normally returns `permalink` on create/update. When it does
     * not, re-read the product; as a last resort use the store's canonical
     * `?p=<id>` URL instead of the wp-admin edit link.
     *
     * @param array<string, mixed> $product
     */
    private function permalinkFor(array $product, string $status): ?string
    {
        $id = (int) ($product['id'] ?? 0);
        $permalink = trim((string) ($product['permalink'] ?? ''));

        if ($permalink === '' && $id > 0) {
            $fresh = $this->getProduct($id);
            $permalink = trim((string) ($fresh['permalink'] ?? ''));
        }

        if ($permalink === '' && $status === 'publish' && $id > 0) {
            $permalink = rtrim($this->storeUrl(), '/') . '/?p=' . $id;
        }

        return $permalink !== '' ? $permalink : null;
    }

    /**
     * Update an existing product (used to publish a previously saved draft).
     *
     * @return array{id: int, status: string, permalink: ?string, edit_link: string, media_ids: array<int>, upload_failures: int, reconciled: bool}
     */
    public function updateProduct(int $id, array $data, string $status = 'publish'): array
    {
        if ($id <= 0) {
            throw new \RuntimeException('invalid product id');
        }

        [$videoMedia, $videoFailures] = $this->videoMedia($data);
        $mode = $this->videoMode($data);

        $payload = $this->buildPayload($data, $this->safeStatus($status));
        if (array_key_exists('category_id', $data)) {
            $payload['categories'] = !empty($data['category_id'])
                ? [['id' => (int) $data['category_id']]]
                : [];
        }
        if ($mode === 'description') {
            $payload = $this->applyVideoEmbeds($payload, $videoMedia);
        }
        // Merge existing image IDs with any newly attached images (no duplicates, keeps existing order).
        $mediaIds = [];
        $failures = 0;
        if (!empty($data['image_ids'])) {
            $mediaIds = array_values(array_unique(array_filter(
                array_map('intval', (array) $data['image_ids']),
                static fn (int $mediaId): bool => $mediaId > 0
            )));
        }
        if (!empty($data['images'])) {
            foreach ((array) $data['images'] as $image) {
                try {
                    $uploadedId = (int) $this->uploadMedia(
                        (string) ($image['name'] ?? 'product.jpg'),
                        (string) ($image['mime'] ?? 'image/jpeg'),
                        (string) ($image['base64'] ?? '')
                    )['id'];
                    if ($uploadedId > 0 && !in_array($uploadedId, $mediaIds, true)) {
                        $mediaIds[] = $uploadedId;
                    }
                } catch (\Throwable $e) {
                    $failures++;
                }
            }
        }
        if ($mediaIds !== []) {
            $payload['images'] = array_map(static fn (int $mediaId): array => ['id' => $mediaId], $mediaIds);
        }

        // Always send the product SKU so clearing it in the bot also clears
        // the live "Product SKU" line.
        $payload['meta_data'][] = [
            'key' => self::RETAILER_TAG_META_KEY,
            'value' => trim((string) ($data['retailer_tag'] ?? '')),
        ];

        $galleryMeta = $this->videoGalleryMeta($videoMedia);
        if ($galleryMeta !== null) {
            // The entry merges with existing meta (WC_Data upserts by key);
            // other stored meta keys are left untouched by this update.
            $payload['meta_data'][] = $galleryMeta;
        }

        $target = $this->safeStatus($status);

        try {
            $product = $this->wcRequest('POST', 'products/' . $id, [
                'json' => $payload,
                'query' => ['_fields' => self::PRODUCT_FIELDS],
            ]);
        } catch (\Throwable $e) {
            // A 5xx/timeout does not mean the transition was rejected. Re-read
            // the product: if it already has the requested status, we are done.
            if ($this->isUncertain($e)) {
                $fresh = $this->getProduct($id);
                if ($fresh !== null && (string) ($fresh['status'] ?? '') === $target) {
                    return [
                        'id' => $id,
                        'status' => $target,
                        'permalink' => $this->permalinkFor($fresh, $target),
                        'edit_link' => $this->editLink($id),
                        'media_ids' => [],
                        'upload_failures' => 0,
                        'reconciled' => true,
                        'video_media' => $videoMedia,
                        'video_failures' => $videoFailures,
                    ];
                }
                throw new \RuntimeException('uncertain: ' . $this->short($e->getMessage()), 0, $e);
            }
            throw $e;
        }

        if (!isset($product['id'])) {
            throw new \RuntimeException('store returned no product id on update');
        }

        return [
            'id' => (int) $product['id'],
            'status' => (string) ($product['status'] ?? $target),
            'permalink' => $this->permalinkFor($product, $target),
            'edit_link' => $this->editLink((int) $product['id']),
            'media_ids' => $mediaIds,
            'upload_failures' => $failures,
            'reconciled' => false,
            'video_media' => $videoMedia,
            'video_failures' => $videoFailures,
        ];
    }

    /** @return array<string, mixed>|null */
    public function getProduct(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return $this->wcRequest('GET', 'products/' . $id, [
                'query' => ['_fields' => self::PRODUCT_FIELDS],
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Backward-compatible helper used by integration checks. */
    public function createDraft(array $data, array $images): array
    {
        return $this->createProduct($data, $images, 'draft', (string) ($data['submission_id'] ?? ''));
    }

    /**
     * All product categories (paginated).
     *
     * @return array<int, array{id: int, name: string, parent: int, slug?: string}>
     * @throws \RuntimeException on API failure
     */
    public function fetchCategories(): array
    {
        $categories = [];
        $page = 1;

        do {
            $batch = $this->wcRequest('GET', 'products/categories', [
                'query' => ['per_page' => 100, 'page' => $page, 'orderby' => 'name', 'order' => 'asc'],
            ]);
            if (!is_array($batch) || $batch === []) {
                break;
            }
            foreach ($batch as $cat) {
                if (isset($cat['id'], $cat['name'])) {
                    $categories[] = [
                        'id' => (int) $cat['id'],
                        'name' => (string) $cat['name'],
                        'parent' => (int) ($cat['parent'] ?? 0),
                        'slug' => (string) ($cat['slug'] ?? ''),
                    ];
                }
            }
            $page++;
        } while (count($batch) === 100 && $page <= 20);

        return $categories;
    }

    /**
     * Store currency (ISO code), or null when it cannot be determined.
     * Cached per request. Used to flag a non-INR configuration instead of
     * silently converting or guessing.
     */
    public function storeCurrency(): ?string
    {
        if ($this->storeCurrency !== null) {
            return $this->storeCurrency;
        }

        try {
            $row = $this->wcRequest('GET', 'settings/general/woocommerce_currency');
            $value = strtoupper(trim((string) ($row['value'] ?? '')));
            if ($value !== '') {
                return $this->storeCurrency = $value;
            }
        } catch (\Throwable $e) {
            // Fall through to the collection endpoint.
        }

        try {
            $rows = $this->wcRequest('GET', 'settings/general');
            foreach ((array) $rows as $row) {
                if (($row['id'] ?? '') === 'woocommerce_currency' && !empty($row['value'])) {
                    return $this->storeCurrency = strtoupper((string) $row['value']);
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Find a previously created product for this submission (reconciliation).
     *
     * Scans a recent date window first (fast when the store has tens of
     * thousands of products), then falls back to a title search for older
     * submissions. The submission meta value is always verified locally
     * because WooCommerce ignores meta_key/meta_value filters on this route.
     *
     * @return array<string, mixed>|null
     */
    public function findBySubmissionId(string $submissionId, string $title = ''): ?array
    {
        if ($submissionId === '') {
            return null;
        }

        $after = gmdate('Y-m-d\TH:i:s', time() - 7 * 86400);

        for ($page = 1; $page <= 5; $page++) {
            try {
                $rows = $this->wcRequest('GET', 'products', [
                    'query' => [
                        'per_page' => 100,
                        'page' => $page,
                        'orderby' => 'date',
                        'order' => 'desc',
                        'after' => $after,
                        '_fields' => self::LOOKUP_FIELDS,
                    ],
                ]);
            } catch (\Throwable $e) {
                break;
            }

            if (!is_array($rows) || $rows === []) {
                break;
            }

            $match = $this->matchSubmission($rows, $submissionId);
            if ($match !== null) {
                return $match;
            }
            if (count($rows) < 100) {
                break;
            }
        }

        // Older submission (or an incomplete/failed window scan): narrow by title.
        $title = trim($title);
        if ($title !== '') {
            try {
                $rows = $this->wcRequest('GET', 'products', [
                    'query' => [
                        'search' => $title,
                        'per_page' => 100,
                        '_fields' => self::LOOKUP_FIELDS,
                    ],
                ]);
                $match = $this->matchSubmission((array) $rows, $submissionId);
                if ($match !== null) {
                    return $match;
                }
            } catch (\Throwable $e) {
                // Fall through: no reconciliation possible.
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array<string, mixed>|null
     */
    private function matchSubmission(array $products, string $submissionId): ?array
    {
        foreach ($products as $product) {
            foreach ((array) ($product['meta_data'] ?? []) as $meta) {
                if (($meta['key'] ?? '') !== self::SUBMISSION_META_KEY) {
                    continue;
                }
                if ((string) ($meta['value'] ?? '') !== $submissionId) {
                    continue;
                }
                $id = (int) ($product['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }

                return [
                    'id' => $id,
                    'status' => (string) ($product['status'] ?? ''),
                    'permalink' => $this->permalinkFor($product, (string) ($product['status'] ?? '')),
                    'edit_link' => $this->editLink($id),
                    'media_ids' => [],
                    'upload_failures' => 0,
                ];
            }
        }

        return null;
    }

    /**
     * Create a category — only invoked when ALLOW_CATEGORY_CREATE is explicitly enabled.
     *
     * @throws \RuntimeException on API failure
     */
    public function createCategory(string $name, int $parentId = 0): array
    {
        $payload = ['name' => $name];
        if ($parentId > 0) {
            $payload['parent'] = $parentId;
        }
        $created = $this->wcRequest('POST', 'products/categories', ['json' => $payload]);
        if (!isset($created['id'])) {
            throw new \RuntimeException('category create returned no id');
        }

        return [
            'id' => (int) $created['id'],
            'name' => (string) ($created['name'] ?? $name),
            'parent' => (int) ($created['parent'] ?? $parentId),
        ];
    }

    public function storeUrl(): string
    {
        return $this->url;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function buildPayload(array $data, string $status): array
    {
        $desc = trim((string) ($data['description'] ?? ''));
        $short = trim((string) ($data['short_description'] ?? ''));
        if ($short === '') {
            $short = $desc;
        }
        $payload = [
            'name' => (string) ($data['title'] ?? ''),
            'type' => 'simple',
            'status' => $status,
            'description' => '',
            'short_description' => $short,
        ];

        // MRP is regular_price. Never put money in the description.
        $regular = $this->numericPrice(
            (string) ($data['mrp'] ?? $data['regular_price'] ?? $data['price'] ?? '')
        );
        $sale = $this->numericPrice((string) ($data['sale_price'] ?? ''));

        if ($regular !== '') {
            $payload['regular_price'] = $regular;
        }
        if ($sale !== '' && ($regular === '' || (float) $sale < (float) $regular)) {
            $payload['sale_price'] = $sale;
        }

        if (!empty($data['tags'])) {
            $payload['tags'] = array_values(array_map(
                static fn (string $tag): array => ['name' => $tag],
                array_filter((array) $data['tags'], static fn ($t): bool => trim((string) $t) !== '')
            ));
        }
        if (!empty($data['attributes'])) {
            $attributes = [];
            foreach ((array) $data['attributes'] as $attr) {
                $name = trim((string) ($attr['name'] ?? ''));
                $value = trim((string) ($attr['value'] ?? ''));
                if ($name !== '' && $value !== '') {
                    $attributes[] = ['name' => $name, 'visible' => true, 'options' => [$value]];
                }
            }
            if ($attributes !== []) {
                $payload['attributes'] = $attributes;
            }
        }
        if (!empty($data['category_id'])) {
            $payload['categories'] = [['id' => (int) $data['category_id']]];
        }

        return $payload;
    }

    private function numericPrice(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        // Defence in depth: accept "₹1,499", "INR 1499" but store only digits.
        $value = (string) preg_replace('/[^\d.,]/u', '', $value);
        $value = str_replace(',', '', $value);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            return '';
        }
        $float = (float) $value;

        return $float > 0 ? $value : '';
    }

    private function safeStatus(string $status): string
    {
        return in_array($status, self::VALID_STATUSES, true) ? $status : 'draft';
    }

    /**
     * Video media for a create/update: the URLs already uploaded for a draft
     * are reused (never re-uploaded); fresh submissions upload their clips.
     * A failed video upload never blocks the product.
     *
     * @param array<string, mixed> $data
     * @return array{0: array<int, array{id: int, url: string}>, 1: int}
     */
    private function videoMedia(array $data): array
    {
        $existing = [];
        foreach ((array) ($data['video_media'] ?? []) as $entry) {
            if (is_array($entry) && (int) ($entry['id'] ?? 0) > 0) {
                $existing[] = ['id' => (int) $entry['id'], 'url' => (string) ($entry['url'] ?? '')];
            }
        }
        if ($existing !== []) {
            return [$existing, 0];
        }

        $raw = [];
        foreach ((array) ($data['videos'] ?? []) as $entry) {
            if (is_array($entry) && (string) ($entry['base64'] ?? '') !== '') {
                $raw[] = $entry;
            }
        }
        if ($raw === []) {
            return [[], 0];
        }

        $uploaded = [];
        foreach ($raw as $video) {
            try {
                $uploaded[] = $this->uploadMedia(
                    (string) ($video['name'] ?? 'product-video.mp4'),
                    (string) ($video['mime'] ?? 'video/mp4'),
                    (string) $video['base64']
                );
            } catch (\Throwable $e) {
                // A video is garnish on the page; the product must still go out.
            }
        }

        return [$uploaded, count($raw) - count($uploaded)];
    }

    /**
     * Legacy placement: an inline <video> player at the top of the
     * description. Only used when VIDEO_EMBED=description, because galleries
     * (see videoGalleryMeta) show clips alongside the photos instead.
     *
     * @param array<string, mixed> $payload
     * @param array<int, array{id: int, url: string}> $videoMedia
     * @return array<string, mixed>
     */
    private function applyVideoEmbeds(array $payload, array $videoMedia): array
    {
        $tags = '';
        foreach ($videoMedia as $media) {
            $url = trim((string) ($media['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $tags .= '<figure class="wa-product-video"><video controls playsinline preload="metadata" src="'
                . htmlspecialchars($url, ENT_QUOTES) . '"></video></figure>' . "\n";
        }

        if ($tags === '') {
            return $payload;
        }

        $payload['description'] = $tags . (string) ($payload['description'] ?? '');

        return $payload;
    }

    /**
     * Where clips end up: 'gallery' (WooCommerce 11+ product gallery, the
     * default), 'description' (inline player above the copy) or 'none'.
     */
    private function videoMode(array $data): string
    {
        $mode = strtolower(trim((string) ($data['video_mode'] ?? 'gallery')));

        return $mode === 'description' || $mode === 'none' ? $mode : 'gallery';
    }

    /**
     * WooCommerce 11+ shows gallery videos natively: the clip's attachment id
     * goes into the `_wc_video_gallery` post meta as JSON items and the
     * gallery template renders it as a slide next to the photos (autoplay
     * muted, with a live preview on the thumbnail row).
     *
     * Positions are clamped to the gallery length, so large values simply
     * append the clips after the photos.
     *
     * @param array<int, array{id: int, url: string}> $videoMedia
     * @return array{key: string, value: string}|null
     */
    private function videoGalleryMeta(array $videoMedia): ?array
    {
        $items = [];
        foreach ($videoMedia as $index => $media) {
            $id = (int) ($media['id'] ?? 0);
            if ($id > 0) {
                $items[] = ['id' => $id, 'position' => 1000 + $index];
            }
        }

        if ($items === []) {
            return null;
        }

        $json = json_encode($items, JSON_UNESCAPED_SLASHES) ?: '[]';

        return ['key' => '_wc_video_gallery', 'value' => $json];
    }

    /**
     * @return array{id: int, url: string}
     */
    private function uploadMedia(string $name, string $mime, string $base64): array
    {
        if ($this->wpUser === '' || $this->wpAppPassword === '') {
            throw new \RuntimeException('missing WordPress media credentials');
        }

        $binary = base64_decode($base64, true);
        if ($binary === false || $binary === '') {
            throw new \RuntimeException('image payload was not valid base64');
        }

        $filename = $this->safeFilename($name, $mime);

        // A retry (or a full product re-run after a 500) must reuse an
        // attachment that already landed instead of creating a duplicate.
        $existing = $this->findExistingMedia($filename);
        if ($existing !== null) {
            return $existing;
        }

        $attempts = 3;
        $lastError = '';
        $retriedRestRoute = false;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $res = $this->http->post($this->wpUrl('wp/v2/media'), [
                    'headers' => [
                        'Authorization' => 'Basic ' . base64_encode($this->wpUser . ':' . $this->wpAppPassword),
                        'Content-Type' => $mime,
                        'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                        'Accept' => 'application/json',
                    ],
                    'body' => $binary,
                    'http_errors' => false,
                ]);
            } catch (GuzzleException $e) {
                $lastError = $e->getMessage();
                // The upload may have completed before the connection dropped.
                $existing = $this->findExistingMedia($filename);
                if ($existing !== null) {
                    return $existing;
                }
                if ($attempt < $attempts) {
                    usleep(300000 * $attempt);
                }
                continue;
            }

            $status = $res->getStatusCode();
            $media = json_decode((string) $res->getBody(), true) ?: [];

            if ($status < 300 && isset($media['id'])) {
                return [
                    'id' => (int) $media['id'],
                    'url' => (string) ($media['source_url'] ?? ''),
                ];
            }

            if ($status === 404 && $this->restStyle === 'auto' && !$this->useRestRoute && !$retriedRestRoute) {
                $this->useRestRoute = true;
                $retriedRestRoute = true;
                $attempt = 0; // retry once through rest_route
                continue;
            }

            $lastError = (string) ($media['message'] ?? $media['code'] ?? ('HTTP ' . $status));
            if ($status === 401 || $status === 403 || $status === 415) {
                break; // auth / unsupported-type errors will not be fixed by retrying
            }

            // Transient host/proxy failures: a 5xx can be sent after the
            // attachment was created, so check before retrying blindly.
            if (in_array($status, [408, 425, 429, 500, 502, 503, 504], true)) {
                $existing = $this->findExistingMedia($filename);
                if ($existing !== null) {
                    return $existing;
                }
                if ($attempt < $attempts) {
                    usleep(300000 * $attempt);
                }
            }
        }

        throw new \RuntimeException('media upload failed: ' . $this->short($lastError));
    }

    /**
     * Look up an attachment by the deterministic filename the bot uses.
     * Returns null on any error: a failed lookup must never block an upload.
     *
     * @return array{id: int, url: string}|null
     */
    private function findExistingMedia(string $filename): ?array
    {
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        if ($stem === '') {
            return null;
        }

        $url = $this->wpUrl('wp/v2/media');
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query([
            'search' => $stem,
            'per_page' => 20,
        ]);

        try {
            $res = $this->http->get($url, [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($this->wpUser . ':' . $this->wpAppPassword),
                    'Accept' => 'application/json',
                ],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            return null;
        }

        if ($res->getStatusCode() >= 300) {
            return null;
        }

        $rows = json_decode((string) $res->getBody(), true);
        if (!is_array($rows)) {
            return null;
        }

        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $path = parse_url((string) ($row['source_url'] ?? ''), PHP_URL_PATH);
            $base = is_string($path) ? pathinfo($path, PATHINFO_FILENAME) : '';
            if ($base === $stem || str_starts_with($base, $stem . '-')) {
                return [
                    'id' => (int) $row['id'],
                    'url' => (string) ($row['source_url'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int|string, mixed>
     * @throws WooRequestException on transport failure or a non-2xx response
     */
    protected function wcRequest(string $method, string $path, array $options = []): array
    {
        $options['headers'] = array_merge([
            'Authorization' => 'Basic ' . base64_encode($this->key . ':' . $this->secret),
            'Accept' => 'application/json',
        ], $options['headers'] ?? []);

        if (isset($options['json'])) {
            $options['headers']['Content-Type'] = 'application/json';
        }

        $attempts = strtoupper($method) === 'GET' ? 3 : 1;
        $retriedRestRoute = false;
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $url = $this->wcUrl($path, (array) ($options['query'] ?? []));
            $requestOptions = $options;
            unset($requestOptions['query']);

            try {
                $res = $this->http->request($method, $url, $requestOptions + ['http_errors' => false]);
            } catch (GuzzleException $e) {
                $lastError = $e;
                if ($attempt < $attempts) {
                    usleep(300000 * $attempt);
                    continue;
                }
                break;
            }

            $status = $res->getStatusCode();

            if ($status === 404 && $this->restStyle === 'auto' && !$this->useRestRoute && !$retriedRestRoute) {
                $this->useRestRoute = true;
                $retriedRestRoute = true;
                $attempt = 0; // retry once through rest_route
                continue;
            }

            $raw = (string) $res->getBody();
            $decoded = json_decode($raw, true);

            if ($status < 300) {
                if (!is_array($decoded)) {
                    // The write may have been applied; only the body is unusable.
                    throw new WooRequestException(
                        "Unexpected WooCommerce response for {$method} {$path} (HTTP {$status})",
                        $status,
                        false,
                        true,
                        $this->requestContext($method, $path, $status, $res, $raw, [])
                    );
                }

                return $decoded;
            }

            $body = is_array($decoded) ? $decoded : [];
            $message = (string) ($body['message'] ?? $body['error'] ?? '');
            if ($message === '') {
                $message = trim((string) preg_replace('/\s+/', ' ', strip_tags($raw)));
            }
            if ($message === '') {
                $message = 'HTTP ' . $status;
            }

            if ($status >= 500 && $attempt < $attempts) {
                usleep(300000 * $attempt);
                continue;
            }

            throw new WooRequestException(
                "WooCommerce {$method} {$path} failed ({$status}): " . $this->short($message),
                $status,
                false,
                $status >= 500,
                $this->requestContext($method, $path, $status, $res, $raw, $body)
            );
        }

        throw new WooRequestException(
            "WooCommerce {$method} {$path} failed: " . $this->short($lastError ? $lastError->getMessage() : 'unknown error'),
            0,
            true,
            true,
            ['method' => $method, 'path' => $path],
            $lastError
        );
    }

    /**
     * Safe, log-only details about a failed response (never sent to customers).
     *
     * @param \Psr\Http\Message\ResponseInterface $res
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function requestContext(
        string $method,
        string $path,
        int $status,
        \Psr\Http\Message\ResponseInterface $res,
        string $raw,
        array $body
    ): array {
        $excerpt = (string) ($body['message'] ?? $body['error'] ?? '');
        if ($excerpt === '') {
            $excerpt = strip_tags($raw);
        }
        $excerpt = trim((string) preg_replace('/\s+/', ' ', $excerpt));

        $context = [
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'content_type' => $res->getHeaderLine('content-type'),
        ];

        foreach (['server', 'cf-ray'] as $header) {
            $value = trim($res->getHeaderLine($header));
            if ($value !== '') {
                $context[str_replace('-', '_', $header)] = $value;
            }
        }

        $context['body'] = mb_substr($excerpt, 0, 300);

        return $context;
    }

    /** @param array<string, mixed> $query */
    private function wcUrl(string $path, array $query = []): string
    {
        $path = ltrim($path, '/');
        $url = $this->useRestRoute || $this->restStyle === 'rest_route'
            ? $this->url . '/index.php?rest_route=/wc/v3/' . $path
            : $this->url . '/wp-json/wc/v3/' . $path;

        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        return $url;
    }

    private function wpUrl(string $path): string
    {
        $path = ltrim($path, '/');

        return $this->useRestRoute || $this->restStyle === 'rest_route'
            ? $this->url . '/index.php?rest_route=/' . $path
            : $this->url . '/wp-json/' . $path;
    }

    private function isUncertain(\Throwable $e): bool
    {
        if ($e instanceof WooRequestException) {
            return $e->isAmbiguous();
        }

        $msg = $e->getMessage();

        return str_contains($msg, 'timed out')
            || str_contains($msg, 'Timeout')
            || str_contains($msg, 'cURL error 28')
            || str_contains($msg, 'Connection refused')
            || preg_match('/failed \((?:5\d\d)\)/', $msg) === 1;
    }

    private function editLink(int $productId): string
    {
        return $this->url . '/wp-admin/post.php?post=' . $productId . '&action=edit';
    }

    private function short(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) (preg_replace('/\s+/', ' ', $text) ?? $text));

        return strlen($text) > 180 ? substr($text, 0, 177) . '...' : $text;
    }

    private function safeFilename(string $name, string $mime): string
    {
        $name = pathinfo($name, PATHINFO_FILENAME);
        $name = preg_replace('/[^a-zA-Z0-9\-_]/', '-', (string) $name);
        $name = trim((string) preg_replace('/-+/', '-', $name), '-');
        $ext = match (strtolower($mime)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'video/quicktime' => 'mov',
            'video/3gpp', 'video/3gp' => '3gp',
            'video/mp4' => 'mp4',
            default => 'jpg',
        };

        return ($name !== '' ? $name : 'product') . '.' . $ext;
    }
}
