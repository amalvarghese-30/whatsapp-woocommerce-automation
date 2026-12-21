<?php

declare(strict_types=1);

/**
 * Sync the bot's category cache from the target WooCommerce store.
 *
 * Usage:
 *   php bin/sync-taxonomy.php
 *
 * Reads WOOREST_* from .env, fetches every category page, writes
 * var/cache/categories.json (used by the bot) and var/cache/taxonomy.json
 * (a human-readable tree for review). Prints names and counts only — never
 * credentials.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Support\Logger;
use App\Woo\CategoryService;
use App\Woo\ProductService;
use App\Woo\TaxonomySync;
use Dotenv\Dotenv;

$root = dirname(__DIR__);
Dotenv::createImmutable($root)->safeLoad();

$env = static function (string $key, string $default = '') {
    $value = $_ENV[$key] ?? getenv($key);

    return ($value === false || $value === null || $value === '') ? $default : (string) $value;
};

Logger::registerSecrets([
    $env('META_ACCESS_TOKEN'),
    $env('META_APP_SECRET'),
    $env('OPENAI_API_KEY'),
    $env('GEMINI_API_KEY'),
    $env('WOOREST_KEY'),
    $env('WOOREST_SECRET'),
    $env('WOOREST_WP_APP_PASSWORD'),
]);

if ($env('WOOREST_URL') === '' || $env('WOOREST_KEY') === '' || $env('WOOREST_SECRET') === '') {
    fwrite(STDERR, "WOOREST_URL / WOOREST_KEY / WOOREST_SECRET are not configured.\n");
    exit(2);
}

$products = new ProductService(
    $env('WOOREST_URL'),
    $env('WOOREST_KEY'),
    $env('WOOREST_SECRET'),
    $env('WOOREST_WP_USER'),
    $env('WOOREST_WP_APP_PASSWORD'),
    $env('WOOREST_REST_STYLE', 'auto')
);

$categories = new CategoryService(
    $products,
    $root . '/var/cache/categories.json',
    (int) $env('CATEGORY_CACHE_TTL', '900'),
    $env('ALLOW_CATEGORY_CREATE', 'false') === 'true'
);

$sync = new TaxonomySync($products, $categories, $root . '/var/cache/taxonomy.json');

try {
    $result = $sync->sync();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Taxonomy sync failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Source: {$result['source']}\n";
echo 'Currency: ' . ($result['currency'] ?? 'unknown') . "\n";
echo "Categories: {$result['total']}\n";
echo "Roots:\n";
foreach ($result['roots'] as $rootName) {
    echo "  - {$rootName}\n";
}
if ($result['warnings'] !== []) {
    echo "Warnings:\n";
    foreach ($result['warnings'] as $warning) {
        echo "  - {$warning}\n";
    }
}
echo "Cache: {$result['cached_flat']}\n";
echo "Tree:  {$result['export']}\n";
