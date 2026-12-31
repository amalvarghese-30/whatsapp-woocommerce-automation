<?php

declare(strict_types=1);

namespace WACMS;

use App\Pricing\MarginCalculator;
use App\Woo\ProductService;
use App\Woo\WooRequestException;
use Throwable;

final class Publisher
{
    public static function publishByRef(string $ref): void
    {
        $ref = strtoupper(trim($ref));
        $row = Database::find($ref);
        if ($row === null) {
            return;
        }
        $status = strtoupper((string) ($row['status'] ?? 'NEW'));
        if (in_array($status, ['PUBLISHED', 'CANCELLED'], true)) {
            return;
        }
        if (!Settings::directPublish()) {
            return;
        }
        if (!Database::claimForPublish($ref)) {
            return;
        }

        try {
            $fresh = Database::find($ref);
            if ($fresh === null) {
                return;
            }
            self::publish($fresh);
        } finally {
            Database::releasePublishLock($ref);
        }
    }


    public static function publish(array $row): array
    {
        $ref = (string) ($row['ref'] ?? '');
        if ($ref === '') {
            return ['ok' => false, 'message' => 'Missing ref'];
        }

        $base = WooRepository::baseUrl();
        if ($base === '') {
            return ['ok' => false, 'message' => 'Woo base URL must use HTTPS'];
        }

        $media = Database::media($ref);
        [$images, $videos, $included] = self::prepareMedia($media);
        if ($images === []) {
            return ['ok' => false, 'message' => 'At least one included photo is required'];
        }

        $saleRaw = trim((string) ($row['sale_price'] ?? ''));
        $marginRaw = trim((string) ($row['margin'] ?? ''));
        $baseRaw = trim((string) ($row['base_price'] ?? ''));
        $mrpRaw = trim((string) ($row['mrp'] ?? ''));

        $hasExplicitPrices = $mrpRaw !== '' || $saleRaw !== '';
        $resolution = MarginService::apply($row, $ref);
        $margin = $resolution['margin'];
        $source = (string) ($resolution['source'] ?? MarginService::NONE);
        $marginApplies = $margin !== null && $margin > 0 && $source !== MarginService::NONE;

        // If CMS already has explicit MRP/sale and no margin rule is actively
        // driving pricing, publish those exact values (do not derive/overwrite).
        if (!($hasExplicitPrices && !$marginApplies)) {
            if ($saleRaw !== '' || $marginRaw !== '' || $baseRaw !== '' || $mrpRaw !== '') {
                $priceBase = $saleRaw !== '' ? $saleRaw : ($baseRaw !== '' ? $baseRaw : $mrpRaw);
                $saleAmount = is_numeric($priceBase) ? (float) $priceBase : 0.0;
                if ($saleAmount <= 0) {
                    return ['ok' => false, 'message' => 'Selling price is required'];
                }

                if ($margin === null || $margin <= 0) {
                    return ['ok' => false, 'message' => 'Margin is required. Set a rule or enter an override, then retry.'];
                }
                $basePrice = (string) ($resolution['base_price'] ?? (string) $saleAmount);
                $derivedMrp = (string) ($resolution['mrp'] ?? MarginCalculator::originalMrp($saleAmount));
                $derivedSale = (string) ($resolution['sale_price'] ?? MarginCalculator::sellingPrice($saleAmount, $margin));
                $settings = Settings::get();
                Database::update($ref, [
                    'base_price' => $basePrice,
                    'sale_price' => $derivedSale,
                    'margin' => (string) $margin,
                    'mrp' => $derivedMrp,
                    'margin_source' => $source,
                    'margin_mode' => ($source === MarginService::MANUAL) ? 'manual' : 'auto',
                    'margin_default' => (string) $settings['global_margin'],
                ]);
                $row['base_price'] = $basePrice;
                $row['sale_price'] = $derivedSale;
                $row['margin'] = (string) $margin;
                $row['mrp'] = $derivedMrp;
                $row['margin_source'] = $source;
                Database::log($ref, 'margin_resolved', $resolution['label'] . ' => ₹' . $margin . ' · source ' . $source, 'system');
            }
        }

        $tagIds = is_array($row['woo_tag_ids'] ?? null) ? array_map('intval', $row['woo_tag_ids']) : [];
        $desc = trim((string) ($row['description'] ?? ''));
        $short = trim((string) ($row['short_description'] ?? ''));
        $text = $desc !== '' ? $desc : $short;
        $payload = [
            'title' => (string) ($row['title'] ?? ''),
            'description' => '',
            'short_description' => $text,
            'mrp' => (string) ($row['mrp'] ?? ''),
            'sale_price' => (string) ($row['sale_price'] ?? ''),
            'category_id' => !empty($row['category_id']) ? (int) $row['category_id'] : null,
            'tags' => is_array($row['ai_tags'] ?? null) ? $row['ai_tags'] : [],
            'retailer_tag' => (string) ($row['retailer_tag'] ?? ''),
            'keywords' => (array) ($row['analysis']['keywords'] ?? []),
            'attributes' => (array) ($row['analysis']['attributes'] ?? []),
            'seo_title' => (string) ($row['analysis']['seo_title'] ?? ''),
            'seo_description' => (string) ($row['analysis']['seo_description'] ?? ''),
            'videos' => $videos,
            'video_mode' => 'gallery',
        ];
        if ($tagIds !== []) {
            foreach (WooRepository::tagNames($tagIds) as $name) {
                $payload['tags'][] = $name;
            }
            $payload['tags'] = array_values(array_unique(array_filter(array_map('strval', $payload['tags']))));
        }

        $imageIds = [];
        $newImages = [];
        foreach ($included as $item) {
            if ((string) ($item['type'] ?? '') !== 'image' || str_starts_with((string) ($item['name'] ?? ''), 'thumb-')) {
                continue;
            }
            $attachmentId = (int) ($item['attachment_id'] ?? 0);
            if ($attachmentId > 0) {
                $imageIds[] = $attachmentId;
            } else {
                $newImages[] = [
                    'name' => (string) ($item['name'] ?? 'image'),
                    'mime' => (string) ($item['mime'] ?? 'image/jpeg'),
                    'base64' => MediaStorage::readBase64($item),
                ];
            }
        }
        $updatePayload = $payload;
        $updatePayload['image_ids'] = $imageIds;
        // Upload any newly added images that do not have a Woo attachment ID yet.
        $updatePayload['images'] = $newImages;

        try {
            $service = new ProductService(
                $base,
                (string) (defined('WA_CMS_WOO_KEY') ? WA_CMS_WOO_KEY : ''),
                (string) (defined('WA_CMS_WOO_SECRET') ? WA_CMS_WOO_SECRET : ''),
                (string) (defined('WA_CMS_WOO_USER') ? WA_CMS_WOO_USER : ''),
                (string) (defined('WA_CMS_WOO_APP_PASSWORD') ? WA_CMS_WOO_APP_PASSWORD : '')
            );

            $productId = (int) ($row['woo_product_id'] ?? 0) ?: (int) ($row['product_id'] ?? 0);
            $result = null;
            if ($productId > 0) {
                try {
                    $result = $service->updateProduct($productId, $updatePayload, 'publish');
                } catch (WooRequestException $e) {
                    if ($e->statusCode() !== 404) {
                        throw $e;
                    }
                    Database::update($ref, ['product_id' => null, 'woo_product_id' => null]);
                    Database::log($ref, 'publish_reconcile', 'Stored product no longer exists; looking it up again');
                    $existing = $service->findBySubmissionId($ref, (string) ($row['title'] ?? ''));
                    $productId = (int) ($existing['id'] ?? 0);
                    if ($productId > 0) {
                        $result = $service->updateProduct($productId, $updatePayload, 'publish');
                    }
                }
            }
            if ($result === null) {
                $result = $service->createProduct($payload, $images, 'publish', $ref);
            }
            $productId = (int) ($result['id'] ?? 0);
            $permalink = trim((string) ($result['permalink'] ?? ''));
            $actualStatus = strtolower(trim((string) ($result['status'] ?? 'publish')));

            if ($productId <= 0 || $actualStatus !== 'publish') {
                $message = $productId <= 0
                    ? 'Store returned no product id'
                    : 'Store returned status "' . $actualStatus . '" instead of publish';
                Database::update($ref, ['status' => 'FAILED', 'error' => $message]);
                Database::log($ref, 'publish_failed', $message . ' · product ' . ($productId ?: '?'));

                return ['ok' => false, 'message' => $message];
            }

            self::storeAttachmentIds($ref, $included, (array) ($result['media_ids'] ?? []));
            $finalImageCount = max(count($imageIds), count($images));
            Database::update($ref, [
                'status' => 'PUBLISHED',
                'error' => '',
                'product_id' => $productId,
                'woo_product_id' => $productId,
                'woo_permalink' => $permalink,
                'permalink' => $permalink,
                'woo_status' => 'publish',
                'published_at' => current_time('mysql'),
            ]);
            Database::log($ref, 'published', 'Product ID ' . ($productId ?: '?'));
            self::notifyWhatsAppPublished($ref, $row, $productId, $permalink, $finalImageCount, count($videos));
            self::notifyTelegramPublished($ref, $row, $productId, $permalink, $finalImageCount, count($videos));

            return [
                'ok' => true,
                'message' => 'Published product #' . ($productId ?: '?'),
                'product_id' => $productId,
                'permalink' => $permalink,
            ];
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 500);
            Database::update($ref, ['status' => 'FAILED', 'error' => $message]);
            Database::log($ref, 'publish_failed', $message);

            return ['ok' => false, 'message' => $message];
        }
    }

    public static function prepareMedia(array $media): array
    {
        $images = [];
        $videos = [];
        $included = [];
        foreach ($media as $item) {
            if (empty($item['include_in_product'])) {
                continue;
            }
            $type = (string) ($item['type'] ?? '');
            $name = (string) ($item['name'] ?? 'media');
            $entry = [
                'name' => $name,
                'mime' => (string) ($item['mime'] ?? ''),
                'base64' => MediaStorage::readBase64($item),
            ];
            $included[] = $item;
            if ($type === 'video') {
                $videos[] = $entry;
            } elseif ($type === 'image' && !str_starts_with($name, 'thumb-')) {
                $images[] = $entry;
            }
        }

        return [$images, $videos, $included];
    }

    private static function storeAttachmentIds(string $ref, array $included, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $existing = [];
        $missing = [];
        foreach ($included as $item) {
            if ((string) ($item['type'] ?? '') !== 'image' || str_starts_with((string) ($item['name'] ?? ''), 'thumb-')) {
                continue;
            }
            if ((int) ($item['attachment_id'] ?? 0) > 0) {
                $existing[] = $item;
            } else {
                $missing[] = $item;
            }
        }
        // Order matches ProductService::updateProduct(): existing image_ids first, then newly uploaded images.
        $ordered = array_merge($existing, $missing);
        foreach ($ordered as $index => $item) {
            $id = (int) ($ids[$index] ?? 0);
            if ($id > 0 && (int) ($item['attachment_id'] ?? 0) !== $id) {
                Database::updateMedia($ref, (int) ($item['id'] ?? 0), ['attachment_id' => $id]);
            }
        }
    }

    /** Send a non-blocking WhatsApp confirmation once a product is published live. */
    private static function notifyWhatsAppPublished(
        string $ref,
        array $row,
        int $productId,
        string $permalink,
        int $imageCount,
        int $videoCount
    ): void {
        $to = preg_replace('/\D+/', '', (string) ($row['sender'] ?? ''));
        $token = defined('WA_CMS_META_ACCESS_TOKEN') ? trim((string) WA_CMS_META_ACCESS_TOKEN) : '';
        $phoneId = defined('WA_CMS_META_PHONE_NUMBER_ID') ? trim((string) WA_CMS_META_PHONE_NUMBER_ID) : '';
        if ($to === '' || $token === '' || $phoneId === '' || !function_exists('wp_remote_post')) {
            return;
        }

        $title = trim((string) ($row['title'] ?? 'Product'));
        $price = trim((string) ($row['sale_price'] ?? $row['mrp'] ?? $row['base_price'] ?? ''));
        $vendorTag = trim((string) ($row['retailer_tag'] ?? ''));
        $mediaParts = [];
        if ($imageCount > 0) {
            $mediaParts[] = $imageCount . ' ' . ($imageCount === 1 ? 'image' : 'images');
        }
        if ($videoCount > 0) {
            $mediaParts[] = $videoCount . ' ' . ($videoCount === 1 ? 'video' : 'videos');
        }

        $lines = [
            '✅ Published Live · Ref #' . strtoupper($ref),
            'Product #' . ($productId ?: '?') . ($title !== '' ? ': ' . $title : ''),
        ];
        if ($vendorTag !== '') {
            $lines[] = 'Vendor Tag: ' . $vendorTag;
        }
        if ($price !== '') {
            $lines[] = 'Price: ₹' . $price;
        }
        if ($mediaParts !== []) {
            $lines[] = 'Media: ' . implode(', ', $mediaParts);
        }
        if ($permalink !== '') {
            $lines[] = 'Link: ' . $permalink;
        }

        try {
            $resp = wp_remote_post('https://graph.facebook.com/v21.0/' . rawurlencode($phoneId) . '/messages', [
                'timeout' => 8,
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'messaging_product' => 'whatsapp',
                    'to' => $to,
                    'type' => 'text',
                    'text' => ['body' => implode("\n", $lines)],
                ]),
            ]);
            if (is_wp_error($resp)) {
                Database::log($ref, 'wa_notify_failed', mb_substr($resp->get_error_message(), 0, 200));
                return;
            }
            $code = (int) wp_remote_retrieve_response_code($resp);
            if ($code >= 200 && $code < 300) {
                Database::log($ref, 'wa_notify_sent', 'Product #' . ($productId ?: '?'));
            } else {
                Database::log($ref, 'wa_notify_failed', 'HTTP ' . $code);
            }
        } catch (Throwable $e) {
            Database::log($ref, 'wa_notify_failed', mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** Send a non-blocking Telegram confirmation once a product is published live. */
    private static function notifyTelegramPublished(
        string $ref,
        array $row,
        int $productId,
        string $permalink,
        int $imageCount,
        int $videoCount
    ): void {
        $token = defined('WA_CMS_TELEGRAM_BOT_TOKEN') ? trim((string) WA_CMS_TELEGRAM_BOT_TOKEN) : '';
        $chatId = defined('WA_CMS_TELEGRAM_CHAT_ID') ? trim((string) WA_CMS_TELEGRAM_CHAT_ID) : '';
        if ($token === '' || $chatId === '' || !function_exists('wp_remote_post')) {
            return;
        }

        $title = trim((string) ($row['title'] ?? 'Product'));
        $price = trim((string) ($row['sale_price'] ?? $row['mrp'] ?? $row['base_price'] ?? ''));
        $vendorTag = trim((string) ($row['retailer_tag'] ?? ''));
        $mediaParts = [];
        if ($imageCount > 0) {
            $mediaParts[] = $imageCount . ' ' . ($imageCount === 1 ? 'image' : 'images');
        }
        if ($videoCount > 0) {
            $mediaParts[] = $videoCount . ' ' . ($videoCount === 1 ? 'video' : 'videos');
        }

        $lines = [
            '✅ Published Live · Ref #' . strtoupper($ref),
            'Product #' . ($productId ?: '?') . ($title !== '' ? ': ' . $title : ''),
        ];
        if ($vendorTag !== '') {
            $lines[] = 'Vendor Tag: ' . $vendorTag;
        }
        if ($price !== '') {
            $lines[] = 'Price: ₹' . $price;
        }
        if ($mediaParts !== []) {
            $lines[] = 'Media: ' . implode(', ', $mediaParts);
        }
        if ($permalink !== '') {
            $lines[] = 'Link: ' . $permalink;
        }

        try {
            $resp = wp_remote_post('https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage', [
                'timeout' => 8,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => wp_json_encode([
                    'chat_id' => $chatId,
                    'text' => implode("\n", $lines),
                ]),
            ]);
            if (is_wp_error($resp)) {
                Database::log($ref, 'tg_notify_failed', mb_substr($resp->get_error_message(), 0, 200));
                return;
            }
            $code = (int) wp_remote_retrieve_response_code($resp);
            if ($code >= 200 && $code < 300) {
                Database::log($ref, 'tg_notify_sent', 'Product #' . ($productId ?: '?'));
            } else {
                Database::log($ref, 'tg_notify_failed', 'HTTP ' . $code);
            }
        } catch (Throwable $e) {
            Database::log($ref, 'tg_notify_failed', mb_substr($e->getMessage(), 0, 200));
        }
    }
}
