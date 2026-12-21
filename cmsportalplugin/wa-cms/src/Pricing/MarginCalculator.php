<?php

declare(strict_types=1);

namespace App\Pricing;

final class MarginCalculator
{
    private const RULES = [
        ['terms' => ['ray ban', 'rayban'], 'margin' => 800],
        ['terms' => ['okley', 'oakley'], 'margin' => 1200],
        ['terms' => ['hype watch', 'hype'], 'margin' => 2000],
        ['terms' => ['karan watch studio', 'karan', 'watch studio'], 'margin' => 2000],
        ['terms' => ['nawaz 18 mj', 'nawaz', 'wall clock'], 'margin' => 2000],
        ['terms' => ['ak trending'], 'margin' => 390],
        ['terms' => ['bci reseller'], 'margin' => 350],
        ['terms' => ['babu oh'], 'margin' => 700],
        ['terms' => ['param 9', 'loafers'], 'margin' => 600],
        ['terms' => ['vasu wallet', 'vasu'], 'margin' => 180],
        ['terms' => ['rashid'], 'margin' => 320],
        ['terms' => ['tabrez'], 'margin' => 700],
        ['terms' => ['united bags'], 'margin' => 500],
        ['terms' => ['premium bags adda', 'bags adda'], 'margin' => 600],
        ['terms' => ['open store'], 'margin' => 2000],
        ['terms' => ['rv keychain', 'rv keychains'], 'margin' => 180],
        ['terms' => ['cap4u', 'cap 4 u', 'caps', 'cap'], 'margin' => 500],
        ['terms' => ['garment', 'garments', 'dress', 'maxi', 'kurta', 'shirt', 't shirt', 'jeans', 'trouser'], 'margin' => 500],
        ['terms' => ['electronic', 'electronics', 'gadget', 'gadgets'], 'margin' => 900],
        ['terms' => ['ladies bag', 'lady bag', 'hand bag', 'sling bag', 'ladies purse', 'trolley bag', 'duffle bag', 'laptop bag', 'bags'], 'margin' => 700],
        ['terms' => ['perfume'], 'margin' => 500, 'above' => 600, 'premium_margin' => 1100],
        ['terms' => ["ladie s shoes", 'ladies shoes', "women s shoes", 'women shoes'], 'margin' => 600],
        ['terms' => ['crocs'], 'margin' => 500],
        ['terms' => ["men s shoes", 'mens shoes', 'men shoes'], 'margin' => 600],
        ['terms' => ['watch', 'watches'], 'margin' => 1000],
        ['terms' => ['belt', 'belts'], 'margin' => 600],
        ['terms' => ['wallet', 'wallets'], 'margin' => 500],
        ['terms' => ['sunglasses', 'sun glasses'], 'margin' => 800, 'above' => 500, 'premium_margin' => 1200],
        ['terms' => ['necklace', 'necklaces'], 'margin' => 200],
        ['terms' => ['pen', 'pens'], 'margin' => 700],
    ];

    public static function suggestFor(array $context, float $price = 0.0): ?int
    {
        $parts = [];
        foreach (['title', 'name', 'description', 'short_description', 'retailer_tag', 'category_label', 'category', 'category_path'] as $key) {
            $parts[] = self::flatten($context[$key] ?? null);
        }
        foreach (['analysis', 'fields'] as $key) {
            $block = $context[$key] ?? null;
            if (!is_array($block)) {
                continue;
            }
            $fields = ['title', 'description', 'short_description', 'tags', 'keywords'];
            if ($key === 'fields') {
                $fields[] = 'category';
                $fields[] = 'category_label';
            }
            foreach ($fields as $field) {
                $parts[] = self::flatten($block[$field] ?? null);
            }
        }
        $haystack = self::normalize(implode(' ', $parts));
        if ($haystack === '') {
            return $price > 0 && $price < 500 ? 300 : null;
        }

        foreach (self::RULES as $rule) {
            foreach ($rule['terms'] as $term) {
                $needle = self::normalize($term);
                if ($needle === '') {
                    continue;
                }
                if (preg_match('/(?<![a-z0-9])' . preg_quote($needle, '/') . '(?![a-z0-9])/', $haystack) === 1) {
                    if (isset($rule['above'], $rule['premium_margin']) && $price > (float) $rule['above']) {
                        return (int) $rule['premium_margin'];
                    }

                    return (int) $rule['margin'];
                }
            }
        }

        return $price > 0 && $price < 500 ? 300 : null;
    }

    public static function originalMrp(float $fetched): string
    {
        return self::amount(max(0.0, $fetched) * 3);
    }

    public static function sellingPrice(float $fetched, int $margin): string
    {
        return self::amount(max(0.0, $fetched) + max(0, $margin));
    }

    public static function amount(float $value): string
    {
        if ($value <= 0) {
            return '0';
        }

        $formatted = number_format(round($value, 2), 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function discountPercent(float $sale, int $mrp): int
    {
        if ($mrp <= 0 || $sale >= $mrp) {
            return 0;
        }

        return (int) round((($mrp - $sale) / $mrp) * 100);
    }

    public static function parseMargin(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/([0-9][0-9,]*(?:\.[0-9]+)?)/', $value, $match) !== 1) {
            return null;
        }
        $amount = (float) str_replace(',', '', $match[1]);
        if ($amount < 0) {
            return null;
        }

        return (int) round($amount);
    }

    private static function flatten($value): string
    {
        if (is_array($value)) {
            return implode(' ', array_map([self::class, 'flatten'], $value));
        }
        if (is_bool($value) || $value === null) {
            return '';
        }

        return trim((string) $value);
    }

    private static function normalize(string $value): string
    {
        $value = str_replace(['’', '‘', '`'], "'", mb_strtolower($value, 'UTF-8'));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}
