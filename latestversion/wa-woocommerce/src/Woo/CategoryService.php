<?php

declare(strict_types=1);

namespace App\Woo;

use App\Catalog\Audience;
use App\Catalog\Taxonomy;

/**
 * Fetches real WooCommerce categories (with a file cache) and matches product
 * information against them. Never creates categories unless explicitly enabled.
 *
 * The category ids returned here are always ids that exist in the target store;
 * source-site taxonomies (e.g. sharpestbest.com) are reference material only and
 * are never treated as interchangeable ids.
 */
class CategoryService
{
    /**
     * Confidence needed to attach a category without asking. Below it the
     * operator gets a numbered short-list instead of a silent guess.
     */
    public const AUTO_THRESHOLD = 0.83;

    private ProductService $woo;
    private string $cacheFile;
    private int $ttlSeconds;
    private bool $allowCreate;
    private ?Taxonomy $taxonomy = null;
    private int $taxonomyFetchedAt = 0;
    private ?array $rawCache = null;

    public function __construct(ProductService $woo, string $cacheFile, int $ttlSeconds = 900, bool $allowCreate = false)
    {
        $this->woo = $woo;
        $this->cacheFile = $cacheFile;
        $this->ttlSeconds = $ttlSeconds;
        $this->allowCreate = $allowCreate;
    }

    /**
     * All store categories, or null when the API could not be reached
     * (caller must fall back to a typed category name).
     *
     * @return array<int, array{id: int, name: string, parent: int}>|null
     */
    public function all(): ?array
    {
        if ($this->rawCache !== null) {
            return $this->rawCache;
        }

        // Fresh cache?
        if (is_file($this->cacheFile)) {
            $raw = json_decode((string) file_get_contents($this->cacheFile), true);
            if (is_array($raw) && isset($raw['fetched_at'], $raw['categories'])
                && (time() - (int) $raw['fetched_at']) < $this->ttlSeconds) {
                $this->taxonomyFetchedAt = (int) $raw['fetched_at'];
                $this->rawCache = $this->decodeNames($raw['categories']);

                return $this->rawCache;
            }
        }

        try {
            $categories = $this->woo->fetchCategories();
        } catch (\Throwable $e) {
            // Stale cache beats no answer.
            $raw = is_file($this->cacheFile) ? json_decode((string) file_get_contents($this->cacheFile), true) : null;
            if (is_array($raw) && isset($raw['categories'])) {
                $this->taxonomyFetchedAt = (int) ($raw['fetched_at'] ?? 0);
                $this->rawCache = $this->decodeNames($raw['categories']);

                return $this->rawCache;
            }

            return null;
        }

        @file_put_contents($this->cacheFile, json_encode([
            'fetched_at' => time(),
            'categories' => $categories,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);

        $this->taxonomyFetchedAt = time();
        $this->rawCache = $this->decodeNames($categories);

        return $this->rawCache;
    }

    /**
     * Hierarchical view of the store taxonomy (built from the same cache).
     */
    public function taxonomy(): ?Taxonomy
    {
        if ($this->taxonomy !== null) {
            return $this->taxonomy;
        }

        $categories = $this->all();
        if ($categories === null) {
            return null;
        }

        return $this->taxonomy = Taxonomy::fromFlat($categories);
    }

    /** Force a fresh fetch (used by the explicit sync command / admin route). */
    public function refresh(): ?Taxonomy
    {
        $this->rawCache = null;
        $this->taxonomy = null;
        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }

        return $this->taxonomy();
    }

    public function cacheFile(): string
    {
        return $this->cacheFile;
    }

    public function allowCreate(): bool
    {
        return $this->allowCreate;
    }

    /**
     * @param array<int, array{id: int, name: string, parent?: int}> $categories
     * @return array<int, array{id: int, name: string, parent?: int}>
     */
    private function decodeNames(array $categories): array
    {
        foreach ($categories as &$cat) {
            if (isset($cat['name']) && is_string($cat['name'])) {
                $cat['name'] = html_entity_decode($cat['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        unset($cat);

        return $categories;
    }

    /**
     * Backward-compatible single-name match. New code should use matchProduct().
     *
     * @param array<int, array{id: int, name: string, parent: int}> $categories
     * @return array{id: int, name: string, confidence: string}|null
     */
    public function match(string $suggested, array $categories): ?array
    {
        $taxonomy = Taxonomy::fromFlat($categories);
        $result = $taxonomy->search($suggested, null, 1)[0] ?? null;
        if ($result === null) {
            return null;
        }

        return [
            'id' => $result['id'],
            'name' => $result['name'],
            'confidence' => $result['confidence'] >= 0.99 ? 'exact' : 'fuzzy',
        ];
    }

    /**
     * Match the AI product analysis against the real taxonomy.
     *
     * @param array<string, mixed> $analysis
     * @return array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}|null
     */
    public function matchProduct(array $analysis, ?string $audience = null, float $threshold = self::AUTO_THRESHOLD): ?array
    {
        $taxonomy = $this->taxonomy();
        if ($taxonomy === null) {
            return null;
        }

        // A full path that exists in the store taxonomy is unambiguous, even
        // when several leaves share the same name.
        $path = trim((string) ($analysis['category_path'] ?? ''));
        if ($path !== '') {
            $byPath = $taxonomy->resolvePath($path);
            if ($byPath !== null) {
                return [
                    'id' => (int) $byPath['id'],
                    'name' => (string) $byPath['name'],
                    'label' => (string) $byPath['label'],
                    'path' => $byPath['path'],
                    'confidence' => 0.95,
                    'reason' => 'path',
                ];
            }
        }

        // Match the explicit category name on its own first. Mixing the title
        // and keywords into the query dilutes an otherwise exact match.
        $category = trim((string) ($analysis['category'] ?? ''));
        if ($category !== '') {
            $hit = $taxonomy->best($category, $audience, $threshold);
            if ($hit !== null) {
                return $hit;
            }
        }

        // The model may name a missing child ("Chairs") under a real broad
        // parent ("Furniture"). Use the closest real path fragment before
        // falling back to the full product query.
        if ($path !== '') {
            $closest = $taxonomy->resolvePathClosest($path, $audience, $threshold);
            if ($closest !== null) {
                $closest['reason'] = 'path-loose';

                return $closest;
            }
        }

        return $taxonomy->best($this->buildQuery($analysis), $audience, $threshold);
    }

    /**
     * Choose the best real category without asking the operator.
     *
     * Returns null when no candidate reaches AUTO_THRESHOLD or when the only
     * candidates are gendered and the audience is unknown — the caller then
     * offers a short-list instead of attaching a guess. Ids always come from
     * the live taxonomy; nothing is invented.
     *
     * @param array<string, mixed> $analysis
     * @return array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}|null
     */
    public function autoAssign(array $analysis, ?string $audience = null): ?array
    {
        $taxonomy = $this->taxonomy();
        if ($taxonomy === null) {
            return null;
        }

        $audience = $audience !== null ? Audience::normalize($audience) : Audience::UNKNOWN;

        $path = trim((string) ($analysis['category_path'] ?? ''));
        if ($path !== '') {
            $byPath = $taxonomy->resolvePath($path);
            if ($byPath !== null) {
                return [
                    'id' => (int) $byPath['id'],
                    'name' => (string) $byPath['name'],
                    'label' => (string) $byPath['label'],
                    'path' => $byPath['path'],
                    'confidence' => 1.0,
                    'reason' => 'path',
                    'audience' => (string) $byPath['audience'],
                ];
            }
        }

        // A strong explicit category name is better than guessing from a long
        // product query. If it is missing or unknown, try the closest real
        // fragment of the model's path before falling back to the title/copy.
        $category = trim((string) ($analysis['category'] ?? ''));
        if ($category !== '') {
            $hit = $taxonomy->best($category, $audience, self::AUTO_THRESHOLD);
            if ($hit !== null) {
                return [
                    'id' => (int) $hit['id'],
                    'name' => (string) $hit['name'],
                    'label' => (string) $hit['label'],
                    'path' => $hit['path'],
                    'confidence' => (float) $hit['confidence'],
                    'reason' => (string) $hit['reason'],
                    'audience' => (string) ($hit['audience'] ?? ''),
                ];
            }
        }

        if ($path !== '') {
            $closest = $taxonomy->resolvePathClosest($path, $audience, self::AUTO_THRESHOLD);
            if ($closest !== null) {
                return [
                    'id' => (int) $closest['id'],
                    'name' => (string) $closest['name'],
                    'label' => (string) $closest['label'],
                    'path' => $closest['path'],
                    'confidence' => (float) $closest['confidence'],
                    'reason' => 'path-loose',
                    'audience' => (string) ($closest['audience'] ?? ''),
                ];
            }
        }

        /** @var array<int, array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string, audience: string}> $ranked */
        $ranked = [];
        $add = static function (array $row, float $weight) use (&$ranked): void {
            $id = (int) $row['id'];
            $score = round(min(1.0, (float) $row['confidence'] * $weight), 3);
            if ($score <= 0.0) {
                return;
            }
            if (!isset($ranked[$id]) || $score > $ranked[$id]['confidence']) {
                $ranked[$id] = [
                    'id' => $id,
                    'name' => (string) $row['name'],
                    'label' => (string) $row['label'],
                    'path' => $row['path'],
                    'confidence' => $score,
                    'reason' => (string) $row['reason'],
                    'audience' => (string) ($row['audience'] ?? ''),
                ];
            }
        };

        // Short, high-signal fields first. These keep exact or near-exact
        // category names from being diluted by long product copy.
        $signals = [
            [(string) ($analysis['category'] ?? ''), 1.15],
            [(string) ($analysis['title'] ?? ''), 1.05],
        ];
        foreach (array_slice((array) ($analysis['keywords'] ?? []), 0, 8) as $keyword) {
            $signals[] = [(string) $keyword, 0.95];
        }
        foreach (array_slice((array) ($analysis['tags'] ?? []), 0, 8) as $tag) {
            $signals[] = [(string) $tag, 0.9];
        }
        foreach ($signals as [$text, $weight]) {
            if (trim($text) === '') {
                continue;
            }
            foreach ($taxonomy->search($text, $audience, 8) as $row) {
                $add($row, (float) $weight);
            }
        }

        // The description is the richest source, but only for categories whose
        // actual name is mentioned. This does not let a single generic word
        // hijack the match.
        $copy = trim(implode(' ', array_filter([
            (string) ($analysis['title'] ?? ''),
            (string) ($analysis['short_description'] ?? ''),
            (string) ($analysis['description'] ?? ''),
            implode(' ', array_slice((array) ($analysis['keywords'] ?? []), 0, 8)),
            implode(' ', array_slice((array) ($analysis['tags'] ?? []), 0, 8)),
        ], static fn (string $part): bool => trim($part) !== '')));
        if ($copy !== '') {
            foreach ($taxonomy->mentions($copy, $audience, 10) as $row) {
                $add($row, 1.0);
            }
        }

        if (!Audience::isGendered($audience)) {
            $neutral = array_filter(
                $ranked,
                static fn (array $row): bool => !Audience::isGendered((string) ($row['audience'] ?? ''))
            );
            if ($neutral === []) {
                // Every real match sits inside a men's/women's branch and the
                // audience is unknown. Attaching one would be a coin flip, so
                // the operator gets a short-list instead.
                return null;
            }
            $ranked = $neutral;
        }

        if ($ranked === []) {
            return null;
        }

        usort($ranked, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);
        $top = $ranked[0];

        return $top['confidence'] >= self::AUTO_THRESHOLD ? $top : null;
    }

    /**
     * Ranked candidates for an operator pick.
     *
     * @param array<string, mixed> $analysis
     * @return array<int, array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}>
     */
    public function productCandidates(array $analysis, ?string $audience = null, int $limit = 8): array
    {
        $taxonomy = $this->taxonomy();
        if ($taxonomy === null) {
            return [];
        }

        return $taxonomy->candidates($this->buildQuery($analysis), $audience, $limit);
    }

    /**
     * Find a category the operator typed, preferring a full path so duplicate
     * leaf names under different parents are unambiguous.
     *
     * @return array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}|null
     */
    public function resolveTyped(string $typed, ?string $audience = null): ?array
    {
        $taxonomy = $this->taxonomy();
        if ($taxonomy === null) {
            return null;
        }

        $byPath = $taxonomy->resolvePath($typed);
        if ($byPath !== null) {
            return [
                'id' => (int) $byPath['id'],
                'name' => (string) $byPath['name'],
                'label' => (string) $byPath['label'],
                'path' => $byPath['path'],
                'confidence' => 1.0,
                'reason' => 'path',
            ];
        }

        return $taxonomy->best($typed, $audience, 0.55);
    }

    /** @return array<int, array<string, mixed>> */
    public function children(int $parentId): array
    {
        return $this->taxonomy()?->children($parentId) ?? [];
    }

    /** @return array<int, string> */
    public function pathNames(int $id): array
    {
        return $this->taxonomy()?->pathNames($id) ?? [];
    }

    public function label(int $id): string
    {
        return $this->taxonomy()?->label($id) ?? '';
    }

    /**
     * @param array<int, array{id: int, name: string, parent: int}> $categories
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function candidates(array $categories, int $limit = 8): array
    {
        $out = [];
        $taxonomy = Taxonomy::fromFlat($categories);
        foreach ($taxonomy->all() as $i => $cat) {
            if ($i >= $limit) {
                break;
            }
            $out[] = [
                'id' => (int) $cat['id'],
                'name' => (string) $cat['name'],
                'label' => ($i + 1) . '. ' . $cat['label'],
            ];
        }

        return $out;
    }

    /**
     * Category rows for an interactive list / numbered fallback.
     *
     * @param array<int, array{id: int, name: string, label: string}> $rows
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function withNumbers(array $rows): array
    {
        $out = [];
        foreach (array_values($rows) as $i => $row) {
            $out[] = $row + ['number' => $i + 1];
        }

        return $out;
    }

    /**
     * Create a category — only when ALLOW_CATEGORY_CREATE is explicitly enabled.
     * Returns null when disabled, keeping the default behaviour of never creating categories.
     *
     * @return array{id: int, name: string, parent: int}|null
     */
    public function maybeCreate(string $name, int $parentId = 0): ?array
    {
        if (!$this->allowCreate || trim($name) === '') {
            return null;
        }

        $created = $this->woo->createCategory(trim($name), $parentId);
        $this->rawCache = null;
        $this->taxonomy = null;

        return $created;
    }

    /** @param array<string, mixed> $analysis */
    private function buildQuery(array $analysis): string
    {
        $parts = [
            (string) ($analysis['category_path'] ?? ''),
            (string) ($analysis['category'] ?? ''),
            (string) ($analysis['title'] ?? ''),
            implode(' ', array_slice((array) ($analysis['keywords'] ?? []), 0, 6)),
            implode(' ', array_slice((array) ($analysis['tags'] ?? []), 0, 6)),
        ];

        return trim(implode(' ', array_filter($parts, static fn (string $p): bool => trim($p) !== '')));
    }
}
