<?php

declare(strict_types=1);

/**
 * Live integration check against a running WooCommerce store.
 * Exercises the SAME ProductService code path the bot uses:
 * image -> WP media upload -> WooCommerce product (draft), then reconciles by
 * submission id to prove idempotency.
 *
 * Requires real credentials in .env (WOOREST_*). Not part of the offline suite.
 *
 * Usage: php tests/woo-check.php /path/to/image.jpg
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Util\ImageProcessor;
use App\Woo\ProductService;
use Dotenv\Dotenv;

Dotenv::createImmutable(dirname(__DIR__))->safeLoad();

$imagePath = $argv[1] ?? null;
if ($imagePath === null || !is_file($imagePath)) {
    fwrite(STDERR, "Usage: php tests/woo-check.php /path/to/image.jpg\n");
    exit(1);
}

$env = static fn (string $k, string $d = '') => $_ENV[$k] ?? getenv($k) ?: $d;

$products = new ProductService(
    (string) $env('WOOREST_URL'),
    (string) $env('WOOREST_KEY'),
    (string) $env('WOOREST_SECRET'),
    (string) $env('WOOREST_WP_USER'),
    (string) $env('WOOREST_WP_APP_PASSWORD')
);

$image = (new ImageProcessor())->process((string) file_get_contents($imagePath), 'image/jpeg', 'integration-test');
$submissionId = 'woo-check-' . date('YmdHis');

$payload = [
    'title' => 'BOT INTEGRATION TEST ' . date('His'),
    'description' => 'Created by tests/woo-check.php to verify the bot -> WooCommerce path.',
    'price' => '12.34',
    'category_id' => null,
    'tags' => ['integration', 'test'],
    'keywords' => ['integration test'],
    'attributes' => [['name' => 'Color', 'value' => 'Black']],
    'seo_title' => 'Integration Test',
    'seo_description' => 'Integration test product.',
];

echo "Creating draft via ProductService->createProduct()...\n";
$result = $products->createProduct($payload, [$image], 'draft', $submissionId);
echo "OK — product #{$result['id']} status={$result['status']} media=" . implode(',', $result['media_ids']) . "\n";
echo "edit: {$result['edit_link']}\n";

echo "Re-running with the same submission id (idempotency check)...\n";
$again = $products->createProduct($payload, [$image], 'draft', $submissionId);
if ((int) $again['id'] === (int) $result['id']) {
    echo "OK — reconciled to product #{$again['id']} (no duplicate created)\n";
} else {
    fwrite(STDERR, "FAIL — a duplicate product #{$again['id']} was created\n");
    exit(1);
}

echo "Run 'php tests/run.php' for the full offline suite.\n";
