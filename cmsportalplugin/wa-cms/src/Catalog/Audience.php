<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Audience classification for products.
 *
 * The store taxonomy is audience-organised at the top level (Mens / Womens /
 * Designer / Bags / Electronics / ...). Not every product is gendered, so
 * "other" and "unknown" are first-class values and must never be coerced into
 * a male/female branch.
 */
final class Audience
{
    public const MEN = 'men';
    public const WOMEN = 'women';
    public const UNISEX = 'unisex';
    public const OTHER = 'other';
    public const UNKNOWN = 'unknown';

    /** @var array<int, string> */
    public const ALL = [self::MEN, self::WOMEN, self::UNISEX, self::OTHER, self::UNKNOWN];

    /** @var array<int, string> */
    public const SOURCES = ['none', 'inferred', 'confirmed', 'user'];

    /** @var array<string, string> */
    private const LABELS = [
        self::MEN => 'Men',
        self::WOMEN => 'Women',
        self::UNISEX => 'Unisex',
        self::OTHER => 'Other / Not applicable',
        self::UNKNOWN => 'Unknown / Needs review',
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        'male' => self::MEN,
        'm' => self::MEN,
        'man' => self::MEN,
        'men' => self::MEN,
        'mens' => self::MEN,
        "men's" => self::MEN,
        'boy' => self::MEN,
        'boys' => self::MEN,
        'gentleman' => self::MEN,
        'gentlemen' => self::MEN,
        'female' => self::WOMEN,
        'f' => self::WOMEN,
        'woman' => self::WOMEN,
        'women' => self::WOMEN,
        'womens' => self::WOMEN,
        "women's" => self::WOMEN,
        'ladies' => self::WOMEN,
        'lady' => self::WOMEN,
        'girl' => self::WOMEN,
        'girls' => self::WOMEN,
        'unisex' => self::UNISEX,
        'neutral' => self::UNISEX,
        'couple' => self::UNISEX,
        'couples' => self::UNISEX,
        'na' => self::OTHER,
        'n/a' => self::OTHER,
        'none' => self::OTHER,
        'not applicable' => self::OTHER,
        'other' => self::OTHER,
        'unknown' => self::UNKNOWN,
        'unsure' => self::UNKNOWN,
        'needs review' => self::UNKNOWN,
    ];

    public static function normalize(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value), 'UTF-8');
        $value = (string) preg_replace('/[^\p{L}\p{N}\/]+/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return self::ALIASES[$value] ?? (in_array($value, self::ALL, true) ? $value : self::UNKNOWN);
    }

    public static function label(string $value): string
    {
        return self::LABELS[self::normalize($value)] ?? self::LABELS[self::UNKNOWN];
    }

    /**
     * Infer an audience from explicit AI output, then linguistic markers in the
     * supplied text, then the matched category path. Never guesses from a bare
     * product type (a watch can be for anyone).
     *
     * @param array<string, mixed> $analysis
     * @param array<int, string>   $textLines
     * @return array{value: string, source: string, confidence: float}
     */
    public static function infer(array $analysis, array $textLines = [], string $categoryPath = ''): array
    {
        $aiValue = self::normalize((string) ($analysis['audience'] ?? ''));
        $aiConfidence = (float) ($analysis['audience_confidence'] ?? 0.0);

        if ($aiValue !== self::UNKNOWN && $aiConfidence >= 0.6) {
            return ['value' => $aiValue, 'source' => 'inferred', 'confidence' => min(1.0, $aiConfidence)];
        }

        $haystack = mb_strtolower(implode("\n", array_merge(
            [
                (string) ($analysis['title'] ?? ''),
                (string) ($analysis['description'] ?? ''),
                (string) ($analysis['short_description'] ?? ''),
                $categoryPath,
            ],
            $textLines
        )), 'UTF-8');

        $markers = [
            self::MEN => ['\bmens?\b', "\bmen's\b", '\bfor men\b', '\bmale\b', '\bboys?\b', '\bgentlemen\b'],
            self::WOMEN => ['\bwomens?\b', "\bwomen's\b", '\bfor women\b', '\bladies\b', '\bfemale\b', '\bgirls?\b'],
            self::UNISEX => ['\bunisex\b', '\bcouples?\b', '\bfor everyone\b', '\ball genders\b'],
        ];

        foreach ($markers as $value => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match('/' . $pattern . '/iu', $haystack) === 1) {
                    return ['value' => $value, 'source' => 'inferred', 'confidence' => 0.7];
                }
            }
        }

        if ($categoryPath !== '') {
            $fromCategory = self::fromCategoryPath($categoryPath);
            if ($fromCategory !== null) {
                return ['value' => $fromCategory, 'source' => 'inferred', 'confidence' => 0.65];
            }
        }

        return ['value' => self::UNKNOWN, 'source' => 'none', 'confidence' => 0.0];
    }

    /** Map a category path such as "Mens > Footwear" to an audience, if explicit. */
    public static function fromCategoryPath(string $path): ?string
    {
        $segments = array_map(
            static fn (string $s): string => self::normalize($s),
            preg_split('/\s*[>›\/]+\s*/u', $path) ?: []
        );

        foreach ($segments as $segment) {
            if ($segment === self::MEN || $segment === self::WOMEN || $segment === self::UNISEX) {
                return $segment;
            }
        }

        return null;
    }

    /** True when the value is usable to gate a gendered category branch. */
    public static function isGendered(string $value): bool
    {
        return in_array(self::normalize($value), [self::MEN, self::WOMEN], true);
    }
}
