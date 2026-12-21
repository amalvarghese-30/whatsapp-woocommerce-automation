<?php

declare(strict_types=1);

/**
 * Map a reference taxonomy (for example the one extracted from sharpestbest.com)
 * onto the target store.
 *
 * Dry-run is the default and is always safe:
 *   php bin/import-taxonomy.php --file=config/taxonomy-sharpestbest.json --dry-run
 *
 * Applying is explicit and requires BOTH:
 *   - ALLOW_CATEGORY_CREATE=true in .env
 *   - --apply
 * plus a confirmation flag:
 *   php bin/import-taxonomy.php --file=... --apply --i-understand-this-writes-to-the-store
 *
 * The script only CREATES missing categories. It never deletes, renames or
 * moves existing categories, and it never reuses a source id as a store id.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Catalog\Taxonomy;
use App\Woo\CategoryService;
use App\Woo\ProductService;
use Dotenv\Dotenv;

$root = dirname(__DIR__);
Dotenv::createImmutable($root)->safeLoad();

$env = static function (string $key, string $default = '') {
    $value = $_ENV[$key] ?? getenv($key);

    return ($value === false || $value === null || $value === '') ? $default : (string) $value;
};

$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        [$k, $v] = array_pad(explode('=', substr($arg, 2), 2), 2, '1');
        $args[$k] = $v;
    }
}

$file = (string) ($args['file'] ?? $root . '/config/taxonomy-sharpestbest.json');
$apply = isset($args['apply']);
$confirmed = isset($args['i-understand-this-writes-to-the-store']);

if (!is_file($file)) {
    fwrite(STDERR, "Reference file not found: {$file}\n");
    exit(2);
}

$reference = json_decode((string) file_get_contents($file), true);
if (!is_array($reference) || !isset($reference['tree']) || !is_array($reference['tree'])) {
    fwrite(STDERR, "Reference file must contain a 'tree' array.\n");
    exit(2);
}

if ($apply && (!$confirmed || $env('ALLOW_CATEGORY_CREATE', 'false') !== 'true')) {
    fwrite(STDERR, "Refusing to write. Set ALLOW_CATEGORY_CREATE=true and pass --i-understand-this-writes-to-the-store.\n");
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
    $apply
);

$flat = $categories->all();
if ($flat === null) {
    fwrite(STDERR, "Could not fetch the target store taxonomy.\n");
    exit(1);
}

$taxonomy = Taxonomy::fromFlat($flat);
$created = 0;
$matched = 0;
$missing = 0;

/**
 * @param array<int, array<string, mixed>> $nodes
 */
$walk = function (array $nodes, int $parentId, string $prefix) use (&$walk, &$created, &$matched, &$missing, &$taxonomy, $categories, $apply): void {
    foreach ($nodes as $node) {
        $name = trim((string) ($node['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $path = $prefix === '' ? $name : $prefix . ' > ' . $name;
        $existing = $taxonomy->resolvePath($path);
        if ($existing === null) {
            // Also accept a leaf match when the parent branch does not exist yet.
            $existing = $taxonomy->search($path, null, 1)[0] ?? null;
            if ($existing !== null && $existing['confidence'] < 0.9) {
                $existing = null;
            }
        }

        if ($existing !== null) {
            $matched++;
            $resolvedId = (int) ($existing['id'] ?? $existing['id']);
            echo "  match   {$path} -> #{$resolvedId} ({$existing['label']})\n";
            $childParent = $resolvedId;
        } elseif ($apply) {
            $row = $categories->maybeCreate($name, $parentId);
            if ($row === null) {
                echo "  SKIP    {$path} (creation disabled)\n";
                $missing++;
                continue;
            }
            $created++;
            $childParent = (int) $row['id'];
            echo "  create  {$path} -> #{$childParent}\n";
            // Keep the local snapshot current so descendants resolve under the
            // newly created parent instead of matching an unrelated branch.
            $fresh = $categories->all();
            if ($fresh !== null) {
                $taxonomy = Taxonomy::fromFlat($fresh);
            }
        } else {
            $missing++;
            $childParent = $parentId;
            echo "  missing {$path}\n";
        }

        if (!empty($node['children']) && is_array($node['children'])) {
            $walk($node['children'], $childParent, $path);
        }
    }
};

echo($apply ? "APPLYING" : "DRY RUN") . " — reference: {$file}\n";
$walk((array) $reference['tree'], 0, '');
echo "\nmatched={$matched} created={$created} missing={$missing}" . ($apply ? '' : ' (dry run, nothing written)') . "\n";

if ($apply) {
    $categories->refresh();
}
