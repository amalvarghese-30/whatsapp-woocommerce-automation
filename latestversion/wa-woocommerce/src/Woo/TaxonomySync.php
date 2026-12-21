<?php

declare(strict_types=1);

namespace App\Woo;

use App\Catalog\Taxonomy;

/**
 * Explicit, auditable taxonomy synchronisation.
 *
 * Reads the authoritative category list from the target WooCommerce store,
 * writes the flat cache used by the bot, and can export a readable tree for
 * documentation / mapping review. It never creates categories on its own.
 */
final class TaxonomySync
{
    private ProductService $woo;
    private CategoryService $categories;
    private string $exportFile;

    public function __construct(ProductService $woo, CategoryService $categories, string $exportFile)
    {
        $this->woo = $woo;
        $this->categories = $categories;
        $this->exportFile = $exportFile;
    }

    /**
     * @return array{
     *   source: string,
     *   currency: ?string,
     *   total: int,
     *   roots: array<int, string>,
     *   warnings: array<int, string>,
     *   export: string,
     *   cached_flat: string
     * }
     */
    public function sync(): array
    {
        $flat = $this->woo->fetchCategories();
        $taxonomy = Taxonomy::fromFlat($flat);

        $dir = dirname($this->categories->cacheFile());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        // Replace the bot cache atomically; CategoryService will pick it up on
        // its next read (or immediately after refresh()).
        @file_put_contents($this->categories->cacheFile(), json_encode([
            'fetched_at' => time(),
            'categories' => $flat,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);

        $this->categories->refresh();

        $tree = $this->tree($taxonomy);
        if (!is_dir(dirname($this->exportFile))) {
            @mkdir(dirname($this->exportFile), 0775, true);
        }
        @file_put_contents($this->exportFile, json_encode([
            'source' => $this->woo->storeUrl(),
            'generated_at' => date(DATE_ATOM),
            'currency' => $this->woo->storeCurrency(),
            'tree' => $tree,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);

        return [
            'source' => $this->woo->storeUrl(),
            'currency' => $this->woo->storeCurrency(),
            'total' => $taxonomy->count(),
            'roots' => array_map(static fn (array $n): string => (string) $n['label'], $taxonomy->roots()),
            'warnings' => $taxonomy->warnings(),
            'export' => $this->exportFile,
            'cached_flat' => $this->categories->cacheFile(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function tree(Taxonomy $taxonomy): array
    {
        $build = static function (int $parentId) use (&$build, $taxonomy): array {
            $out = [];
            foreach ($taxonomy->all() as $node) {
                if ((int) $node['parent'] !== $parentId) {
                    continue;
                }
                $out[] = [
                    'id' => (int) $node['id'],
                    'name' => (string) $node['name'],
                    'slug' => (string) $node['slug'],
                    'audience' => (string) $node['audience'],
                    'children' => $build((int) $node['id']),
                ];
            }

            return $out;
        };

        return $build(0);
    }
}
