<?php

declare(strict_types=1);

namespace WACMS;

use App\Pricing\MarginCalculator;

final class MarginService
{
    public const MANUAL = 'manual';
    public const TAG = 'tag';
    public const CATEGORY = 'category';
    public const GLOBAL = 'global';
    public const LEGACY = 'legacy';
    public const NONE = 'none';

    public static function resolve(array $row, string $ref = '', ?array $settings = null): array
    {
        $config = $settings ?? Settings::get();
        $price = self::basePrice($row);
        $haystack = self::haystack($row);
        $categoryId = (int) ($row['category_id'] ?? 0);

        $manual = self::manualMargin($row);
        if ($manual !== null) {
            return self::result($manual, self::MANUAL, 'Manual override', $price, []);
        }

        $tagHits = self::matchRules($config['tag_rules'] ?? [], $haystack, $price, $categoryId, self::TAG);
        $categoryHits = self::matchRules($config['category_rules'] ?? [], $haystack, $price, $categoryId, self::CATEGORY);
        $conflicts = [];
        if (count($tagHits) > 1) {
            $conflicts[] = 'tag: ' . self::labels($tagHits);
        }
        if (count($categoryHits) > 1) {
            $conflicts[] = 'category: ' . self::labels($categoryHits);
        }
        if ($tagHits !== [] && $categoryHits !== []) {
            $conflicts[] = 'tag vs category: ' . self::labels(array_merge($tagHits, $categoryHits));
        }

        // Priority: manual override -> explicit category rule -> official sheet category ID margin
        //           -> tag rule -> global default -> legacy text lookup.
        $winner = $categoryHits[0] ?? null;
        if ($winner !== null) {
            if ($conflicts !== [] && $ref !== '') {
                Database::log($ref, 'margin_conflict', implode(' | ', $conflicts), 'system');
            }

            return self::result((int) $winner['margin'], (string) $winner['source'], (string) $winner['label'], $price, $conflicts);
        }

        // Any regular men's (69) or ladies (100) watch priced above ₹5,000 is treated as a Designer Watch (₹2,000 margin).
        if (in_array($categoryId, [69, 100], true) && $price > 5000.0) {
            return self::result(2000, self::CATEGORY, 'Designer Watch (> ₹5,000)', $price, $conflicts);
        }

        $sheetMargin = MarginCalculator::forCategoryId($categoryId);
        if ($sheetMargin !== null && $sheetMargin > 0) {
            return self::result($sheetMargin, self::CATEGORY, 'Category ID ' . $categoryId, $price, $conflicts);
        }

        $winner = $tagHits[0] ?? null;
        if ($winner !== null) {
            if ($conflicts !== [] && $ref !== '') {
                Database::log($ref, 'margin_conflict', implode(' | ', $conflicts), 'system');
            }

            return self::result((int) $winner['margin'], (string) $winner['source'], (string) $winner['label'], $price, $conflicts);
        }

        $global = max(0, (int) ($config['global_margin'] ?? 0));
        $below = max(0, (int) ($config['global_below'] ?? 0));
        if ($global > 0 && ($below === 0 || ($price > 0 && $price < $below))) {
            return self::result($global, self::GLOBAL, 'Global default', $price, $conflicts);
        }

        $legacy = MarginCalculator::suggestFor($row, $price);
        if ($legacy !== null && $legacy > 0) {
            return self::result($legacy, self::LEGACY, 'Legacy lookup', $price, $conflicts);
        }

        return self::result(null, self::NONE, 'No rule matched', $price, $conflicts);
    }

    public static function apply(array $row, string $ref = ''): array
    {
        return self::resolve($row, $ref);
    }

    public static function basePrice(array $row): float
    {
        $raw = trim((string) ($row['base_price'] ?? ''));
        if ($raw === '' || !is_numeric($raw)) {
            $raw = trim((string) ($row['sale_price'] ?? ''));
        }
        if ($raw === '' || !is_numeric($raw)) {
            $raw = trim((string) ($row['mrp'] ?? ''));
        }

        return is_numeric($raw) ? max(0.0, (float) $raw) : 0.0;
    }

    private static function manualMargin(array $row): ?int
    {
        $override = trim((string) ($row['margin_override'] ?? ''));
        if ($override !== '') {
            $value = MarginCalculator::parseMargin($override);

            return $value !== null && $value > 0 ? $value : null;
        }

        $mode = strtolower(trim((string) ($row['margin_mode'] ?? '')));
        $source = strtolower(trim((string) ($row['margin_source'] ?? '')));
        if ($mode === self::MANUAL || $source === self::MANUAL) {
            $value = MarginCalculator::parseMargin(trim((string) ($row['margin'] ?? '')));

            return $value !== null && $value > 0 ? $value : null;
        }

        return null;
    }

    private static function haystack(array $row): string
    {
        $parts = [
            (string) ($row['title'] ?? ''),
            (string) ($row['description'] ?? ''),
            (string) ($row['short_description'] ?? ''),
            (string) ($row['retailer_tag'] ?? ''),
            (string) ($row['category_label'] ?? ''),
            (string) ($row['raw_text'] ?? ''),
        ];
        foreach (['ai_tags', 'woo_tag_ids', 'woo_tag_names'] as $key) {
            $parts[] = self::flatten($row[$key] ?? null);
        }
        $analysis = $row['analysis'] ?? null;
        if (is_array($analysis)) {
            foreach (['tags', 'keywords', 'title', 'description', 'short_description'] as $key) {
                $parts[] = self::flatten($analysis[$key] ?? null);
            }
        }

        return self::normalize(implode(' ', $parts));
    }

    private static function flatten($value): string
    {
        if (is_array($value)) {
            return implode(' ', array_map([self::class, 'flatten'], $value));
        }
        if (!is_scalar($value)) {
            return '';
        }

        return (string) $value;
    }

    private static function normalize(string $value): string
    {
        $value = str_replace(['’', '‘', '`'], "'", mb_strtolower($value, 'UTF-8'));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private static function matchRules(array $rules, string $haystack, float $price, int $categoryId, string $source): array
    {
        $hits = [];
        $order = 0;
        foreach (array_values($rules) as $rule) {
            if (!is_array($rule) || empty($rule['active'])) {
                continue;
            }
            $ruleCategoryId = (int) ($rule['category_id'] ?? 0);
            $match = self::normalize((string) ($rule['match'] ?? ''));
            $categoryHit = $ruleCategoryId > 0 && $ruleCategoryId === $categoryId;
            $textHit = $match !== '' && preg_match('/(?<![a-z0-9])' . preg_quote($match, '/') . '(?![a-z0-9])/', $haystack) === 1;
            if (!$categoryHit && !$textHit) {
                continue;
            }
            $above = max(0, (int) ($rule['above'] ?? 0));
            $premium = max(0, (int) ($rule['premium_margin'] ?? 0));
            $margin = max(0, (int) ($rule['margin'] ?? 0));
            if ($above > 0 && $premium > 0 && $price > (float) $above) {
                $margin = $premium;
            }
            if ($margin <= 0) {
                continue;
            }
            $hits[] = [
                'margin' => $margin,
                'source' => $source,
                'label' => $match !== '' ? $match : ('Category ' . $ruleCategoryId),
                'priority' => (int) ($rule['priority'] ?? 0),
                'order' => $order,
            ];
            $order++;
        }
        usort($hits, static fn (array $a, array $b): int => [$a['priority'], $a['order']] <=> [$b['priority'], $b['order']]);

        return $hits;
    }

    private static function labels(array $hits): string
    {
        return implode(', ', array_map(
            static fn (array $hit): string => (string) $hit['label'] . '=₹' . (string) $hit['margin'],
            $hits
        ));
    }

    public static function prices(float $base, int $margin): array
    {
        $sale = MarginCalculator::sellingPrice($base, $margin);
        $mrp = MarginCalculator::originalMrp($base);
        if ((float) $sale >= (float) $mrp) {
            $mrp = MarginCalculator::amount((float) $sale + ($base * 2));
        }

        return ['mrp' => $mrp, 'sale_price' => $sale];
    }

    private static function result(?int $margin, string $source, string $label, float $base, array $conflicts): array
    {
        $apply = $margin !== null && $base > 0;
        $prices = $apply ? self::prices($base, (int) $margin) : ['mrp' => '', 'sale_price' => ''];

        return [
            'margin' => $margin,
            'source' => $source,
            'label' => $label,
            'conflicts' => $conflicts,
            'price' => $base,
            'base_price' => $apply ? MarginCalculator::amount($base) : '',
            'mrp' => $prices['mrp'],
            'sale_price' => $prices['sale_price'],
        ];
    }
}
