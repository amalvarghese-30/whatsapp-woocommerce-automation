<?php
/**
 * Plugin Name: WA Retailer Tag
 * Description: Prints the WhatsApp bot's retailer tag as a separate item in the product meta.
 * Version: 1.0.0
 * Author: WA Bot
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('woocommerce_product_meta_end', static function (): void {
    if (!function_exists('is_product') || !is_product()) {
        return;
    }

    $product = wc_get_product(get_the_ID());
    if (!$product) {
        return;
    }

    $tag = trim((string) get_post_meta($product->get_id(), '_wa_retailer_tag', true));
    if ($tag === '') {
        return;
    }

    echo '<span class="wa-retailer-tag">Retailer tag: <span class="wa-retailer-tag-value">'
        . esc_html($tag) . '</span></span>';
}, 20);

add_action('wp_head', static function (): void {
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    echo '<style>.wa-retailer-tag{margin-left:.85em}.wa-retailer-tag-value{font-weight:600}</style>';
}, 20);
