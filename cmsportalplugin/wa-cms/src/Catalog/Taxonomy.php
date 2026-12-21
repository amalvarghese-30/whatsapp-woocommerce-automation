<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * An immutable, hierarchical view over a flat WooCommerce category list.
 *
 * WooCommerce returns categories as {id, name, parent}. Matching against bare
 * names is ambiguous ("Wallets" can live under Mens and Womens), so this class
 * keeps parent links, builds full paths, and scores matches with audience
 * awareness. It never invents ids.
 */
final class Taxonomy
{
    /** @var array<int, array<string, mixed>> */
    private array $nodes = [];

    /** @var array<int, array<int, int>> parent id => child ids */
    private array $children = [];

    /** @var array<string, int> normalized full path => id */
    private array $byPath = [];

    /** @var array<int, string> */
    private array $warnings = [];

    /** @param array<int, array{id: int, name: string, parent?: int}> $flat */
    public static function fromFlat(array $flat): self
    {
        $self = new self();
        $byId = [];

        foreach ($flat as $row) {
            if (!isset($row['id'], $row['name'])) {
                continue;
            }
            $id = (int) $row['id'];
            if ($id <= 0) {
                continue;
            }
            $byId[$id] = [
                'id' => $id,
                'name' => html_entity_decode((string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'parent' => (int) ($row['parent'] ?? 0),
                'slug' => (string) ($row['slug'] ?? ''),
            ];
        }

        foreach ($byId as $id => $node) {
            $parent = (int) $node['parent'];
            if ($parent !== 0 && !isset($byId[$parent])) {
                $self->warnings[] = 'category ' . $id . ' references missing parent ' . $parent;
                $node['parent'] = 0;
                $node['orphan'] = true;
            }
            $byId[$id] = $node;
        }

        foreach ($byId as $id => $node) {
            $parent = (int) $node['parent'];
            if ($parent !== 0) {
                $self->children[$parent][] = $id;
            }
        }

        foreach ($byId as $id => $node) {
            $path = self::buildPath($byId, $id);
            $node['path'] = $path;
            $node['label'] = implode(' > ', $path);
            $node['depth'] = max(0, count($path) - 1);
            $node['name_key'] = self::normalize($node['name']);
            $node['path_key'] = implode(' > ', array_map([self::class, 'normalize'], $path));
            $node['audience'] = Audience::fromCategoryPath($node['label']) ?? Audience::UNKNOWN;
            $self->nodes[$id] = $node;
            $self->byPath[$node['path_key']] = $id;
        }

        return $self;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, string>
     */
    private static function buildPath(array $nodes, int $id, int $depth = 0): array
    {
        if ($depth > 20 || !isset($nodes[$id])) {
            return [];
        }
        $node = $nodes[$id];
        $parent = (int) $node['parent'];
        if ($parent === 0 || !isset($nodes[$parent])) {
            return [$node['name']];
        }

        return array_merge(self::buildPath($nodes, $parent, $depth + 1), [$node['name']]);
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return array_values($this->nodes);
    }

    public function count(): int
    {
        return count($this->nodes);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    public function children(int $parentId): array
    {
        $out = [];
        foreach ($this->children[$parentId] ?? [] as $id) {
            if (isset($this->nodes[$id])) {
                $out[] = $this->nodes[$id];
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function roots(): array
    {
        return array_values(array_filter($this->nodes, static fn (array $n): bool => (int) $n['parent'] === 0));
    }

    /** @return array<int, array<string, mixed>> */
    public function leaves(): array
    {
        return array_values(array_filter($this->nodes, fn (array $n): bool => ($this->children[(int) $n['id']] ?? []) === []));
    }

    /** @return array<int, string> */
    public function pathNames(int $id): array
    {
        return $this->nodes[$id]['path'] ?? [];
    }

    public function label(int $id): string
    {
        return (string) ($this->nodes[$id]['label'] ?? '');
    }

    /** @return array<int, string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Resolve a full path like "Mens > Footwear > Men's Shoes" (any order of
     * case / separators) to a node.
     *
     * @return array<string, mixed>|null
     */
    public function resolvePath(string $path): ?array
    {
        $key = implode(' > ', array_map([self::class, 'normalize'], $this->splitPath($path)));

        return isset($this->byPath[$key]) ? $this->nodes[$this->byPath[$key]] : null;
    }

    /** @return array<int, string> */
    private function splitPath(string $path): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\s*[>›»→\/|]+\s*/u', $path) ?: []), static fn (string $s): bool => $s !== ''));
    }

    /**
     * Resolve a path that is close to the store path but not exact.
     *
     * The model may return "Home > Furniture > Chairs" when the store only has
     * "Furniture", or may append an invented leaf. Try the longest contiguous
     * store sub-path first, then each path segment from leaf to root using the
     * normal matcher. This keeps broad categories usable without guessing an id.
     *
     * @return array<string, mixed>|null
     */
    public function resolvePathClosest(string $path, ?string $audience = null, float $threshold = 0.72): ?array
    {
        $parts = $this->splitPath($path);
        $count = count($parts);
        if ($count === 0) {
            return null;
        }

        // Prefer the longest path fragment that exists in the store, e.g.
        // "Furniture > Chairs" over a bare "Furniture" when both exist.
        for ($length = $count; $length >= 2; $length--) {
            for ($start = 0; $start + $length <= $count; $start++) {
                $hit = $this->resolvePath(implode(' > ', array_slice($parts, $start, $length)));
                if ($hit !== null) {
                    return $hit;
                }
            }
        }

        // Fall back to individual segments, leaf first. The normal matcher
        // applies audience rules and a confidence threshold, so an unrelated
        // shared word cannot drag in a category by itself.
        for ($i = $count - 1; $i >= 0; $i--) {
            $hit = $this->best($parts[$i], $audience, $threshold);
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Rank categories against a free-text product description.
     *
     * @return array<int, array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}>
     */
    public function search(string $query, ?string $audience = null, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '' || $this->nodes === []) {
            return [];
        }

        $queryKey = self::normalize($query);
        $queryTokens = self::tokens($query);
        if ($queryTokens === []) {
            return [];
        }

        $audience = $audience !== null ? Audience::normalize($audience) : Audience::UNKNOWN;

        // Only names that exist under both a men's and a women's branch are
        // genuinely ambiguous without an audience. A unique name ("Saree") is
        // evidence enough on its own: audience breaks ties, it must never veto
        // the single real match.
        $ambiguous = $this->ambiguousNames($audience);

        $results = [];

        foreach ($this->nodes as $node) {
            $nameKey = (string) $node['name_key'];
            $pathKey = (string) $node['path_key'];
            $nameTokens = self::tokens((string) $node['name']);
            $pathTokens = self::tokens((string) $node['label']);

            $score = 0.0;
            $reason = '';

            if ($queryKey === $nameKey || $queryKey === $pathKey) {
                $score = 1.0;
                $reason = 'exact';
            } elseif ($queryKey !== '' && $this->containsPhrase($pathKey, $queryKey)) {
                // Whole-phrase containment only: "men" must not match "women".
                $short = min(strlen($queryKey), strlen($pathKey));
                $long = max(1, max(strlen($queryKey), strlen($pathKey)));
                $score = 0.65 + 0.2 * ($short / $long);
                $reason = 'containment';
            } else {
                $overlap = self::overlap($queryTokens, $nameTokens);
                $pathOverlap = self::overlap($queryTokens, $pathTokens);
                $bestOverlap = max($overlap, $pathOverlap * 0.85);

                $similarity = 0.0;
                if ($nameKey !== '') {
                    $maxLen = max(strlen($queryKey), strlen($nameKey));
                    $similarity = $maxLen > 0 ? 1.0 - (levenshtein($queryKey, $nameKey) / $maxLen) : 0.0;
                    $similarity = max(0.0, $similarity);
                }

                // Require real evidence: either most query tokens hit, or the
                // spelling is very close. This blocks a single shared keyword
                // ("bag") from grabbing an unrelated branch.
                if ($bestOverlap < 0.5 && $similarity < 0.82) {
                    continue;
                }

                $score = max($bestOverlap * 0.9, $similarity * 0.8);
                $reason = $bestOverlap >= $similarity ? 'tokens' : 'spelling';
            }

            if ($score <= 0.0) {
                continue;
            }

            $categoryAudience = (string) $node['audience'];
            $score = $this->applyAudience(
                $score,
                $reason,
                $audience,
                $categoryAudience,
                !isset($ambiguous[$nameKey])
            );

            if ($score <= 0.05) {
                continue;
            }

            $results[] = [
                'id' => (int) $node['id'],
                'name' => (string) $node['name'],
                'label' => (string) $node['label'],
                'path' => $node['path'],
                'confidence' => round(min(1.0, $score), 3),
                'reason' => $reason,
                'audience' => (string) $node['audience'],
            ];
        }

        usort($results, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);

        // Drop duplicate ids that can only appear if the input contained them twice.
        $seen = [];
        $unique = [];
        foreach ($results as $result) {
            if (isset($seen[$result['id']])) {
                continue;
            }
            $seen[$result['id']] = true;
            $unique[] = $result;
        }

        return array_slice($unique, 0, max(1, $limit));
    }

    /**
     * Best match at or above $threshold, otherwise null.
     *
     * @return array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}|null
     */
    public function best(string $query, ?string $audience = null, float $threshold = 0.72): ?array
    {
        $results = $this->search($query, $audience, 5);
        $top = $results[0] ?? null;

        return ($top !== null && $top['confidence'] >= $threshold) ? $top : null;
    }

    /**
     * Candidate rows for an operator pick, biased to the inferred audience.
     *
     * @return array<int, array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}>
     */
    public function candidates(string $query, ?string $audience = null, int $limit = 8): array
    {
        $results = $this->search($query, $audience, $limit);
        if (count($results) >= 3) {
            return $results;
        }

        // Fall back to leaves that fit the audience, then any leaves.
        $audience = $audience !== null ? Audience::normalize($audience) : Audience::UNKNOWN;
        $leaves = $this->leaves();
        usort($leaves, static function (array $a, array $b) use ($audience): int {
            $aAud = (string) $a['audience'];
            $bAud = (string) $b['audience'];
            $aScore = ($aAud === $audience && $audience !== Audience::UNKNOWN) ? 2 : ($aAud === Audience::UNKNOWN ? 1 : 0);
            $bScore = ($bAud === $audience && $audience !== Audience::UNKNOWN) ? 2 : ($bAud === Audience::UNKNOWN ? 1 : 0);

            return $bScore <=> $aScore ?: strcmp((string) $a['label'], (string) $b['label']);
        });

        foreach ($leaves as $leaf) {
            if (count($results) >= $limit) {
                break;
            }
            $results[] = [
                'id' => (int) $leaf['id'],
                'name' => (string) $leaf['name'],
                'label' => (string) $leaf['label'],
                'path' => $leaf['path'],
                'confidence' => 0.0,
                'reason' => 'fallback',
            ];
        }

        return $results;
    }

    /**
     * Score categories by whether their name appears in the product copy.
     *
     * `search()` divides by the number of query tokens, so a full product
     * description dilutes even an exact category word to nothing. This method
     * works in the opposite direction: every word of the category name must be
     * present in the text, then the match is scored on the phrase and depth.
     * It is what lets a description such as "silver chronograph watch" attach
     * the real "Watches" category even when the AI's category hint is poor.
     *
     * @return array<int, array{id: int, name: string, label: string, path: array<int, string>, confidence: float, reason: string}>
     */
    public function mentions(string $text, ?string $audience = null, int $limit = 8): array
    {
        $text = trim($text);
        if ($text === '' || $this->nodes === []) {
            return [];
        }

        $textKey = self::normalize($text);
        $textTokens = self::tokens($text);
        if ($textTokens === []) {
            return [];
        }

        $audience = $audience !== null ? Audience::normalize($audience) : Audience::UNKNOWN;
        $results = [];

        foreach ($this->nodes as $node) {
            $nameTokens = self::tokens((string) $node['name']);
            if ($nameTokens === []) {
                continue;
            }

            $hits = 0;
            foreach ($nameTokens as $token) {
                if (in_array($token, $textTokens, true)) {
                    $hits++;
                }
            }

            $required = count($nameTokens);
            $head = (string) end($nameTokens);
            $headHit = $head !== '' && in_array($head, $textTokens, true);
            $partial = false;

            if ($hits < $required) {
                // Multi-word leaf names such as "Wrist Watches" are still a
                // useful signal when the product copy names the head noun.
                if ($hits >= max(1, $required - 1) && $headHit) {
                    $partial = true;
                } else {
                    continue;
                }
            }

            // A one-letter or stop-word category must not match by accident.
            $distinctive = false;
            foreach ($nameTokens as $token) {
                if (mb_strlen($token, 'UTF-8') >= 3 || ctype_digit($token)) {
                    $distinctive = true;
                    break;
                }
            }
            if (!$distinctive) {
                continue;
            }

            $nameKey = (string) $node['name_key'];
            if ($partial) {
                $score = 0.62;
                $reason = 'mention-partial';
            } elseif ($nameKey !== '' && $this->containsPhrase($textKey, $nameKey)) {
                $score = 0.92;
                $reason = 'mention-phrase';
            } else {
                $score = 0.72;
                $reason = 'mention';
            }

            // A deeper node is more specific when both the branch and the leaf
            // name appear in the copy.
            $score += min(0.06, 0.03 * (int) $node['depth']);

            if (in_array($nameKey, [
                'other', 'others', 'misc', 'miscellaneous', 'uncategorized',
                'uncategorised', 'general', 'accessories',
            ], true)) {
                $score -= 0.25;
            }

            // A literal category phrase in the copy is strong evidence on its
            // own; a fuzzy mention still needs the audience.
            $score = $this->applyAudience(
                $score,
                $reason,
                $audience,
                (string) $node['audience'],
                $score >= 0.9
            );
            if ($score <= 0.05) {
                continue;
            }

            $results[] = [
                'id' => (int) $node['id'],
                'name' => (string) $node['name'],
                'label' => (string) $node['label'],
                'path' => $node['path'],
                'confidence' => round(min(1.0, $score), 3),
                'reason' => $reason,
                'audience' => (string) $node['audience'],
            ];
        }

        usort($results, static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence']);

        $seen = [];
        $unique = [];
        foreach ($results as $result) {
            if (isset($seen[$result['id']])) {
                continue;
            }
            $seen[$result['id']] = true;
            $unique[] = $result;
        }

        return array_slice($unique, 0, max(1, $limit));
    }

    /**
     * Apply the audience rules shared by search() and mentions().
     *
     * @param bool $audienceOptional when the match itself is strong (a unique
     *                               category name, or a literal phrase in the
     *                               copy), a missing audience must not demote it
     */
    private function applyAudience(
        float $score,
        string &$reason,
        string $audience,
        string $categoryAudience,
        bool $audienceOptional = false
    ): float {
        if (Audience::isGendered($audience) && Audience::isGendered($categoryAudience)) {
            if ($categoryAudience === $audience) {
                return min(1.0, $score + 0.12);
            }
            $reason .= '+audience-conflict';

            return max(0.0, $score - 0.45);
        }
        if (!Audience::isGendered($audience) && Audience::isGendered($categoryAudience)) {
            // Without evidence we must not silently push a product into a
            // gendered branch, but an unambiguous name is not a guess.
            if ($audienceOptional) {
                return $score;
            }
            $reason .= '+needs-audience';

            return max(0.0, $score - 0.3);
        }
        if (Audience::isGendered($audience) && $categoryAudience === Audience::UNKNOWN) {
            return min(1.0, $score + 0.02);
        }

        return $score;
    }

    /**
     * Name keys that exist under more than one gendered branch, i.e. the names
     * where a missing audience is actually ambiguous.
     *
     * @return array<string, true>
     */
    private function ambiguousNames(string $audience): array
    {
        if (Audience::isGendered($audience)) {
            return [];
        }

        $seen = [];
        foreach ($this->nodes as $node) {
            $nodeAudience = (string) $node['audience'];
            if (!Audience::isGendered($nodeAudience)) {
                continue;
            }
            $seen[(string) $node['name_key']][$nodeAudience] = true;
        }

        $ambiguous = [];
        foreach ($seen as $key => $audiences) {
            if (count($audiences) > 1) {
                $ambiguous[$key] = true;
            }
        }

        return $ambiguous;
    }

    /** @return array<int, array{id: int, name: string, label: string}> */
    public function flattenForPrompt(int $limit = 80): array
    {
        // Roots first: broad categories such as "Furniture" must be visible to
        // the model even when a large store has many leaves. An alphabetical
        // first-N slice can otherwise hide the one category that fits.
        $roots = $this->roots();
        $rest = array_values(array_filter(
            array_values($this->nodes),
            static fn (array $node): bool => (int) $node['parent'] !== 0
        ));

        $out = [];
        foreach (array_merge($roots, $rest) as $node) {
            $out[] = [
                'id' => (int) $node['id'],
                'name' => (string) $node['name'],
                'label' => (string) $node['label'],
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Normalize a category phrase for matching: case, punctuation, common
     * spelling variants and simple plural folding.
     */
    public static function normalize(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = mb_strtolower($value, 'UTF-8');
        $value = str_replace(['&', '’', "'", '`'], [' and ', '', '', ''], $value);
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        $aliases = [
            'mens' => 'men',
            'womens' => 'women',
            'ladies' => 'women',
            'lady' => 'women',
            'girls' => 'women',
            'girl' => 'women',
            'boys' => 'men',
            'boy' => 'men',
            'tshirt' => 't shirt',
            'tshirts' => 't shirt',
            'tee' => 't shirt',
            'tees' => 't shirt',
            'earbud' => 'ear bud',
            'earbuds' => 'ear bud',
            'airpods' => 'airpod',
            'handbag' => 'hand bag',
            'handbags' => 'hand bag',
            'flipflop' => 'flip flop',
            'flipflops' => 'flip flop',
            'footwears' => 'footwear',
            'cloths' => 'clothing',
            'jewellery' => 'jewelry',
        ];

        $tokens = [];
        foreach (explode(' ', $value) as $token) {
            if ($token === '') {
                continue;
            }
            $token = $aliases[$token] ?? $token;
            if (strlen($token) > 3) {
                if (strlen($token) > 4 && str_ends_with($token, 'ies')) {
                    // accessories → accessory
                    $token = substr($token, 0, -3) . 'y';
                } elseif (preg_match('/(?:ches|shes|sses|xes|zes)$/', $token) === 1) {
                    // watches → watch, dresses → dress, boxes → box
                    $token = substr($token, 0, -2);
                } elseif (str_ends_with($token, 's')
                    && !str_ends_with($token, 'ss') && !str_ends_with($token, 'us') && !str_ends_with($token, 'is')) {
                    $token = substr($token, 0, -1);
                }
            }
            $tokens[] = $token;
        }

        return implode(' ', $tokens);
    }

    /** @return array<int, string> */
    private static function tokens(string $value): array
    {
        $normalized = self::normalize($value);
        if ($normalized === '') {
            return [];
        }

        return array_values(array_unique(array_filter(explode(' ', $normalized), static fn (string $t): bool => $t !== '')));
    }

    /** True when $needle appears in $haystack as a whole token sequence. */
    private function containsPhrase(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return false;
        }

        return str_contains(' ' . $haystack . ' ', ' ' . $needle . ' ');
    }

    /**
     * Fraction of query tokens present in the candidate. Weighted so that a
     * two-token query matching one token is 0.5, not 1.0.
     *
     * @param array<int, string> $query
     * @param array<int, string> $candidate
     */
    private static function overlap(array $query, array $candidate): float
    {
        if ($query === [] || $candidate === []) {
            return 0.0;
        }

        $hits = 0;
        foreach ($query as $token) {
            if (in_array($token, $candidate, true)) {
                $hits++;
            }
        }

        return $hits / count($query);
    }
}
