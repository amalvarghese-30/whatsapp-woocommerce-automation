<?php

declare(strict_types=1);

namespace App\Lang;

/**
 * User-facing message catalog. English only, on purpose: one voice, one
 * vocabulary, no translation drift between two sets of copy.
 *
 * Every WhatsApp-facing string in the bot must come from here.
 */
final class Messages
{
    private const STRINGS = [
        'error_generic' => "⚠️ Something went wrong while processing that.\nYour progress is saved. Try again, or send START for a fresh product.",
        'idle_nudge' => 'Send START to begin creating a product.',
        'help' => "Commands:\nSTART — new product\nDONE — analyse now (optional)\nDRAFT — save as draft\nPUBLISH — publish\nEDIT — change details\nMARGIN ON/OFF/AUTO — margin mode\nMARGIN 500 — set this product's margin\nCANCEL — abort\nRETRY — retry the last failed action\n\nTap Submit & Analyze when you have finished sending photos, video and details.",
        'help_cms' => "Commands:\nSTART — new product\nDONE — analyse now (optional)\nEDIT — change details\nMARGIN ON/OFF/AUTO — margin mode\nMARGIN 500 — set this product's margin\nRETRY — retry the last CMS save\n\nPhotos and details go to the CMS for review. Publishing happens only in the CMS.",
        'start_guard_warning' => '⚠️ You have an active product submission (photos/details collected). Starting over will discard it.',
        'start_discarded' => 'Previous submission discarded. Let’s start fresh.',
        'collect_instructions' => "Great! Send everything you have for this product — all in any order:\n\n• One or more product photos, or a short video\n• Title, description, MRP (+ sale price if any)\n• Category, audience, brand, colour, or any other details\n\nSend them across as many messages as you like. When you're done, tap Submit & Analyze.\n\nCommands: START — new product · CANCEL — abort",
        'collect_ack' => 'Received {items} ✅️ — send anything else, or tap Done when you’re finished.',
        'photo_processing' => '📸 Got the photo — processing now, please wait…',
        'photos_processing' => '📸 Got the photos — processing now, please wait…',
        'video_processing' => '🎬 Got the video — processing now, please wait…',
        'videos_processing' => '🎬 Got the videos — processing now, please wait…',
        'media_processing' => '📸 Got the {items} — processing now, please wait…',
        'image_limit' => 'Maximum {max} {unit} per product — this one was not added.',
        'image_invalid' => 'That image is corrupt or unsupported, so I skipped it. Please send a JPG or PNG.',
        'image_duplicate' => 'That photo is already in this product, so I didn’t add it twice.',
        'image_too_large' => 'That image is larger than {maxMb}MB and was not added. Please send a smaller photo.',
        'image_download_failed' => 'I couldn’t download one of the photos (media expired or unavailable). Please re-send that photo.',
        'video_limit' => 'Maximum {max} {unit} per product — this one was not added.',
        'video_invalid' => 'That video is corrupt or in a format I can’t read. Please send an MP4.',
        'video_duplicate' => 'That video is already in this product, so I didn’t add it twice.',
        'video_too_large' => 'That video is larger than {maxMb}MB and was not added. Please send a shorter clip.',
        'video_download_failed' => 'I couldn’t download that video (media expired or unavailable). Please re-send it.',
        'video_unreadable' => 'I couldn’t read anything usable from that video, so I skipped it. Please send photos or a different clip.',
        'unsupported_type' => 'I can work with photos (JPG/PNG/WebP), short videos (MP4) and text. Please send one of those.',
        'collecting_hint' => 'You’re mid-collection. Send all images, videos and description, then tap Done when you’re finished.',
        'analyze_requires_media' => 'I need at least one product photo or video before I can analyse. Please send one.',
        'analyzing' => '✨ Analyzing your photos, video and details…',
        'analysis_failed' => "The AI analysis failed: {reason}\nYour media and details are safe. Tap Submit & Analyze to try again.",
        'category_pick_intro' => '🏷 Last step — pick the category yourself. {count} categories, straight from your store.',
        'category_suggested' => 'Closest match: {label} — not applied, just a hint.',
        'category_pick_hint' => 'Reply with a number (1–{max}), a quick letter, or type the category name. NONE skips it.',
        'category_quick_intro' => '⚡ Quick access — reply with a letter:',
        'category_list_button' => 'Pick one',
        'category_list_body' => '{parent} — {count} subcategories (page {page}/{pages}). Tap “Pick one”.',
        'category_list_more' => 'More options ›',
        'category_list_prev' => '‹ Previous',
        'category_list_back' => '‹ Back',
        'category_list_use' => 'Use “{label}”',
        'category_pick_button' => 'Open category list',
        'category_pick_link' => 'Open the list here: {url}',
        'category_menu_hint' => 'Reply with a number to go deeper.',
        'category_menu_controls' => '0 = back · NONE = no category',
        'category_menu_select' => 'S = pick “{label}”',
        'category_menu_here' => '📂 {label}',
        'category_more_roots' => '…and {count} more (use the button above).',
        'category_api_failed' => 'I couldn’t fetch the store’s categories right now. Type a category name to use (or NONE to skip).',
        'category_not_found_hint' => 'I couldn’t find “{name}” in the store taxonomy, so no category id will be attached. You can type a full path like Mens > Footwear, or NONE.',
        'category_confidence' => '{percent}% match',
        'category_skipped_label' => '— (skipped)',
        'category_not_attached' => '• The category “{name}” was not found in the store, so the product has no category.',
        'clarify_intro' => 'Almost there! I need a couple of things before I can show you the preview:',
        'missing_title' => '• Product title — please send the title',
        'missing_description' => '• Product description — please send it',
        'missing_price' => '• MRP — I couldn’t fetch it from your message. Send it like: MRP 1499 (or ₹1,499)',
        'missing_margin' => '• Margin is handled in CMS, not in this WhatsApp flow.',
        'margin_invalid' => '• “{raw}” doesn’t look like a valid margin. Send a number like 500',
        'margin_status' => 'Margin mode is disabled in this bot.',
        'margin_on' => 'Margin mode is disabled in this bot.',
        'margin_off' => 'Margin mode is disabled in this bot.',
        'margin_auto' => 'Margin mode is disabled in this bot.',
        'margin_ready' => 'Margin mode is disabled in this bot.',
        'margin_set' => 'Margin mode is disabled in this bot.',
        'margin_disabled' => 'Margin mode is disabled in this bot. Pricing/margins are handled in CMS.',
        'price_invalid' => '• “{raw}” doesn’t look like a valid price. Send a number like 1499',
        'sale_invalid' => '• “{raw}” doesn’t look like a valid sale price. Send a number like 999',
        'sale_not_below_mrp' => '• Sale price must be lower than MRP. Send a lower amount, or type NONE to remove the sale price.',
        'mrp_needs_check' => 'MRP needed clarification; please confirm it in the CMS before publishing.',
        'missing_category' => '• Category — type a category name or path, or NONE',
        'retailer_tag_prompt' => "🏷 Category locked in.\nEnter the Product SKU for this product (e.g. WB GLR 44).\nType SKIP to leave it blank.",
        'btn_skip' => 'Skip',
        'ingestion_queued' => '✅ Saved. Processing will continue in the background — you’ll get a message when it’s done.',
        'missing_image' => 'A video can’t be a product image, so this listing has no photo yet. Send at least one photo before saving.',
        'video_embed_failed' => 'Note: the video could not be uploaded to the store, so the product page shows photos only.',
        'preview_header' => '📦 PRODUCT PREVIEW',
        'label_images' => '🖼 Images',
        'label_videos' => '🎬 Videos',
        'label_title' => '📝 Title',
        'label_description' => '📖 Description',
        'label_mrp' => '💰 MRP',
        'label_sale' => '🏷 Sale price',
        'label_margin' => '➕ Margin',
        'label_discount' => '🏷 Discount',
        'label_price' => '💰 Price',
        'label_category' => '🏷 Category',
        'label_audience' => '👤 Audience',
        'label_tags' => '🏷 Tags',
        'label_retailer_tag' => '🏷 Product SKU',
        'label_featured' => '📸 Featured image',
        'value_none' => '—',
        'warnings_header' => '⚠️ Warnings',
        'audience_inferred' => 'inferred',
        'audience_confirmed' => 'confirmed',
        'audience_inferred_hint' => 'Audience was inferred. Reply AUDIENCE: Men / Women / Unisex / Other / Unknown to correct it.',
        'audience_set' => 'Audience set: {value}',
        'currency_mismatch' => 'Currency mismatch: price is in {used} but the store uses {store}. Check before publishing.',
        'description_cleaned' => 'I tidied up the description (removed boilerplate, emojis or markup). Please review it.',
        'confirm_prompt' => 'What would you like to do? Tap a button below. To change details, reply EDIT.',
        'confirm_prompt_no_publish' => 'What would you like to do? Tap Draft or Cancel below. To change details, reply EDIT.',
        'stale_action' => 'That was a button from an older preview — it no longer applies. Here is the current state:',
        'action_not_allowed' => 'I can’t do that right now. Send HELP for the list of commands.',
        'editing_prompt' => "Let’s edit. Send your corrections — any of:\n• Title: New title\n• MRP 1999\n• Sale price 1499\n• Description: ...\n• Category: Mens > Footwear\n• Audience: Women\n• FEATURE 2 (make photo #2 the main photo)\n\nType DONE when finished (photos are kept).",
        'edit_received' => 'Got it — updating.',
        'feature_set' => 'Main photo is now #{n}.',
        'cancel_done' => 'Cancelled — no product was created. Send START to begin again.',
        'cancel_with_draft' => 'Cancelled. The draft #{id} stays in WooCommerce — nothing was deleted. Send START for a new product.',
        'session_expired' => 'Your session expired after {hours} hours, so it was cleared. Send START to begin a new product.',
        'publish_disabled' => 'Publishing is disabled on this bot — both draft and publish actions are unavailable. Enable ENABLE_PUBLISH to allow publishing.',
        'publish_confirm_body' => '⚠️ Publishing will make this product VISIBLE to customers immediately. Publish “{title}”?',
        'publish_back' => 'Okay — still a draft preview. Choose an action.',
        'creating_draft' => '📦 Creating your WooCommerce draft…',
        'updating_draft' => '📦 Updating your saved WooCommerce draft…',
        'creating_publish' => '🚀 Publishing your product…',
        'result_draft' => "✅️ Draft saved!\nProduct: {title}\nID: #{id}\nStatus: draft\nEdit: {link}",
        'result_publish' => "🎉 Product published!\nProduct: {title}\nID: #{id}\nStatus: publish\nView as a customer: {link}",
        'result_warnings' => "⚠️ Note:\n{warnings}",
        'draft_saved_hint' => 'The draft is saved. You can publish it now, or reply DONE to finish. Editing is available with EDIT.',
        'draft_saved_hint_no_publish' => 'The draft is saved. Reply DONE to finish, or EDIT to change it.',
        'draft_done' => 'Done. Send START when you want to create another product.',
        'draft_edit_hint' => 'You can correct this draft. Send Title:, MRP, Sale price, Category: or Audience:, then DONE.',
        'draft_exists_use_start' => 'A draft is already saved. Send START if you want to create a different product.',
        'upload_partial' => '• {failed} of {total} {unit} failed to upload and are NOT attached.',
        'upload_all_failed' => 'All image uploads failed ({reason}). The product was NOT created — your submission is safe. Send RETRY to try again.',
        'create_failed' => "Product creation failed: {reason}\nYour submission is safe. Send RETRY to try again, or CANCEL to abort.",
        'create_uncertain' => 'The store didn’t confirm the result (timeout). I’ll reconcile before retrying — send RETRY.',
        'retry_hint' => 'Type RETRY to try again.',
        'cms_saved' => "Saved to CMS · Ref #{ref}\nNothing is live yet — publish it from the CMS when you’re ready.\nSend START for another product.",
        'cms_published' => "✅ Published to the store · Ref #{ref} · Product #{product_id}\nYour product is live now.\nSend START for another product.",
        'cms_publish_failed' => "Saved to CMS · Ref #{ref}\nAuto-publish failed: {reason}\nNothing is live yet — fix it in the CMS and publish manually.",
        'cms_failed' => "Couldn’t save to CMS: {reason}\nYour submission is safe. Send RETRY to try again.",
        'cms_retry_only' => 'This submission is waiting for CMS. Send RETRY, EDIT or CANCEL — publishing from chat is disabled.',
        'ingestion_collect_instructions' => "Upload all the images and videos of the product with the description and price.\n\nSend them across as many messages as you like. When you have sent everything, tap Done (or reply DONE).",
        'ingestion_start' => '📦 Saving your submission as a WooCommerce draft and sending it to the CMS…',
        'ingestion_published' => "✅ Published · Ref #{ref} · Product #{product_id}\nYour product is live now.\nYour next message starts a new submission.",
        'ingestion_publish_failed' => "⚠️ Saved · Ref #{ref} · Woo draft #{woo_id}\nAuto-publish failed: {reason}\nNothing is live yet — fix it in the CMS and publish manually.\nYour next message starts a new submission.",
        'ingestion_success' => "✅ Saved · Ref #{ref} · Woo draft #{woo_id}\nNothing is live yet — publishing happens only in the CMS.\nYour next message starts a new submission.",
        'ingestion_recovered' => "✅ Saved after retry · Ref #{ref} · Woo draft #{woo_id}\nNothing is live yet — publishing happens only in the CMS.\nYour next message starts a new submission.",
        'ingestion_cms_saved' => "✅ Saved to CMS · Ref #{ref}\n{summary}\nPublishing happens in the CMS (auto-publish runs after the configured delay if enabled).\nYour next message starts a new submission.",
        'ingestion_cms_recovered' => "✅ Saved to CMS after retry · Ref #{ref}\n{summary}\nPublishing happens in the CMS.\nYour next message starts a new submission.",
        'ingestion_failure' => "⚠️ Intake incomplete: {reason}\nYour photos and details are safe. I’ll retry automatically. Nothing is live yet.",
        'already_created' => 'This product was already created — here is the result:',
        'menu_actions' => 'Actions',
        'btn_start_over' => 'Start Over',
        'btn_keep' => 'Keep Going',
        'btn_draft' => 'Save as Draft',
        'btn_publish' => 'Publish',
        'btn_publish_now' => 'Publish now',
        'btn_edit' => 'Edit',
        'btn_retry' => 'Retry',
        'btn_cancel' => 'Cancel',
        'btn_analyze_now' => 'Done',
        'btn_done' => 'Done',
        'btn_confirm_publish' => 'Confirm Publish',
        'btn_back' => 'Back',
    ];

    /**
     * Look up a message and substitute {placeholders}.
     *
     * @param array<string, string|int|float> $vars
     */
    public static function t(string $key, array $vars = []): string
    {
        $template = self::STRINGS[$key] ?? $key;

        foreach ($vars as $k => $v) {
            $template = str_replace('{' . $k . '}', (string) $v, $template);
        }

        return $template;
    }

    /** True when the catalog defines the key (used by tests and guards). */
    public static function has(string $key): bool
    {
        return isset(self::STRINGS[$key]);
    }

    /** @return array<int, string> every message key, for catalog tests */
    public static function keys(): array
    {
        return array_keys(self::STRINGS);
    }

    /**
     * Pick the singular or plural wording for a count.
     *
     * @param array{0: string, 1: string} $forms singular, plural
     */
    public static function plural(int $count, array $forms): string
    {
        return $count === 1 ? $forms[0] : $forms[1];
    }
}
