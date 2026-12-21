<?php

declare(strict_types=1);

namespace App\Catalog;

/**
 * Currency-aware price parsing and validation.
 *
 * WooCommerce price fields are numeric strings: no symbols, no thousands
 * separators. MRP maps to regular_price; sale price is separate and must be
 * lower than MRP. Nothing here invents a price.
 */
final class PriceNormalizer
{
    private const MAX_AMOUNT = 999999999.99;

    /**
     * Parse a user-supplied price string.
     *
     * Supports: "₹1,499", "Rs. 1499/-", "INR 1499", "1,49,999.50", "1499".
     * Plain numbers are only accepted when $allowBare is true (direct answer to
     * a price question) or when a currency marker is present.
     *
     * @return array{amount: string, currency: string, raw: string}|null
     */
    public static function parse(?string $raw, bool $allowBare = false): ?array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $currency = self::detectCurrency($raw);
        $hasMarker = $currency !== '';

        // A currency marker binds the amount that sits next to it. Without
        // this, "16 million colours … ₹4,499" parses as 16: the first number
        // in the text wins instead of the number that carries the marker.
        if ($hasMarker) {
            $bound = self::markerBoundAmount($raw);
            if ($bound !== null) {
                $amount = self::format($bound);
                if ($amount !== null) {
                    return ['amount' => $amount, 'currency' => $currency, 'raw' => $raw];
                }
            }

            // A marker with no amount attached is not a price. Refusing here
            // keeps prose numbers ("16 million") out of the price field.
            return null;
        }

        // Remove labels and currency words/symbols.
        $work = (string) preg_replace(
            '/^(?:mrp|price|rate|cost|amount|selling price|sale price)\s*[:\-]?\s*/iu',
            '',
            $raw
        );
        $work = (string) preg_replace('/\b(?:inr|rs\.?|rupees?|usd|eur|gbp|dollars?|euros?|pounds?)\b/iu', ' ', $work);
        $work = str_replace(['₹', '$', '€', '£', ','], ['', '', '', '', ''], $work);
        $work = (string) preg_replace('/\/-?\s*$/', '', trim($work));

        if (!preg_match('/(\d+(?:\.\d+)?)/', $work, $m)) {
            return null;
        }

        $numeric = $m[1];
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $numeric)) {
            return null;
        }

        if (!$hasMarker && !$allowBare) {
            return null;
        }

        $amount = self::format($numeric);
        if ($amount === null) {
            return null;
        }

        return ['amount' => $amount, 'currency' => $currency, 'raw' => $raw];
    }

    /**
     * Pull labeled prices out of a single line or block. This keeps a line
     * like "MRP 999 Sale 799 Cost 500" from collapsing into one MRP value.
     *
     * @return array<string, string>
     */
    public static function extractMetrics(string $raw): array
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($raw === '') {
            return [];
        }

        $marker = '(?:₹|\$|€|£|\binr\b|\brs\.?(?!\w)|\brupees?\b|\busd\b|\beur\b|\bgbp\b)';
        $amount = '(?:(?:' . $marker . ')\s*[:\-]?\s*)?\d[\d,]*(?:\.\d{1,2})?(?:\s*(?:\/-|' . $marker . '))?';
        $labels = [
            'mrp' => '(?:m\.?r\.?p\.?|max(?:imum)?\s+retail\s+price|regular\s+price|list\s+price)',
            'sale_price' => '(?:sale(?:\s+price)?|selling\s+price|offer\s+price|discounted\s+price|deal\s+price|final\s+price)',
            'cost_price' => '(?:cost(?:\s+price)?|purchase\s+price|dealer\s+price|buying\s+price|wholesale\s+price)',
            'margin' => '(?:margin|profit\s+margin)',
        ];

        $metrics = [];
        foreach ($labels as $key => $label) {
            $pattern = '/(?<!\w)' . $label . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu';
            if (preg_match($pattern, $raw, $match) !== 1) {
                continue;
            }
            $parsed = self::parse(trim($match[1]), true);
            if ($parsed !== null) {
                $metrics[$key] = $parsed['amount'];
                if ($parsed['currency'] !== '') {
                    $metrics['currency'] = $parsed['currency'];
                }
            }
        }

        return $metrics;
    }

    public static function extractMrp(string $raw, bool $genericLabels = true, bool $saleAsMargin = false): array
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($raw === '') {
            return ['mrp' => '', 'sale_price' => '', 'margin' => '', 'source' => 'none', 'conflicts' => [], 'currency' => ''];
        }

        $marker = '(?:₹|\$|€|£|\binr\b|\brs\.?(?!\w)|\brupees?\b|\busd\b|\beur\b|\bgbp\b)';
        $amount = '(?:(?:' . $marker . ')\s*[:\-]?\s*)?\d+(?:,\d+)*(?:\.\d{1,2})?(?:\s*(?:\/-|' . $marker . '))?';
        $mrpLabel = '(?:m\.?r\.?p\.?|max(?:imum)?\s+retail(?:\s+price)?|regular\s+price|list\s+price|was(?:\s+price)?|original(?:\s+price)?|crossed(?:\s+out)?(?:\s+price)?|strike(?:d)?(?:\s+out)?(?:\s+price)?)';
        $saleLabel = $saleAsMargin
            ? '(?:sale\s+price|selling\s+price|offer\s+price|discounted\s+price|deal\s+price|final\s+price|now(?:\s+price)?|current\s+price)'
            : '(?:sale(?:\s+price)?|selling\s+price|offer\s+price|discounted\s+price|deal\s+price|final\s+price|now(?:\s+price)?|current\s+price)';
        $marginLabel = '(?:sale(?!\s+price))';

        $mrpCandidates = [];
        $saleCandidates = [];
        $marginCandidates = [];
        $markerCandidates = [];
        $covered = [];

        foreach ([
            '/(' . $amount . ')\s*(?<!\w)' . $mrpLabel . '(?!\w)/iu',
            '/(?<!\w)' . $mrpLabel . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu',
        ] as $pattern) {
            preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $start = $match[0][1];
                $end = $start + strlen($match[0][0]);
                if (self::overlaps($covered, $start, $end)) {
                    continue;
                }
                $covered[] = [$start, $end];
                $parsed = self::parse(trim($match[1][0]), true);
                if ($parsed !== null) {
                    $mrpCandidates[] = ['amount' => $parsed['amount'], 'start' => $match[1][1], 'generic' => false];
                }
            }
        }

        foreach ([
            '/(?<!\w)' . $saleLabel . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu',
            '/(' . $amount . ')\s*(?<!\w)' . $saleLabel . '(?!\w)/iu',
        ] as $pattern) {
            preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $start = $match[0][1];
                $end = $start + strlen($match[0][0]);
                if (self::overlaps($covered, $start, $end)) {
                    continue;
                }
                $covered[] = [$start, $end];
                $parsed = self::parse(trim($match[1][0]), true);
                if ($parsed !== null) {
                    $saleCandidates[] = ['amount' => $parsed['amount'], 'start' => $match[1][1]];
                }
            }
        }

        if ($saleAsMargin) {
            foreach ([
                '/(?<!\w)' . $marginLabel . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu',
                '/(' . $amount . ')\s*(?<!\w)' . $marginLabel . '(?!\w)/iu',
            ] as $pattern) {
                preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    $start = $match[0][1];
                    $end = $start + strlen($match[0][0]);
                    if (self::overlaps($covered, $start, $end)) {
                        continue;
                    }
                    $covered[] = [$start, $end];
                    $parsed = self::parse(trim($match[1][0]), true);
                    if ($parsed !== null) {
                        $marginCandidates[] = ['amount' => $parsed['amount'], 'start' => $match[1][1]];
                    }
                }
            }
        }

        if ($genericLabels) {
            $genericMrpLabel = '(?:price|rate)';
            foreach ([
                '/(?<!\w)' . $genericMrpLabel . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu',
                '/(' . $amount . ')\s*(?<!\w)' . $genericMrpLabel . '(?!\w)/iu',
            ] as $pattern) {
                preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    $start = $match[0][1];
                    $end = $start + strlen($match[0][0]);
                    if (self::overlaps($covered, $start, $end)) {
                        continue;
                    }
                    $covered[] = [$start, $end];
                    $parsed = self::parse(trim($match[1][0]), true);
                    if ($parsed !== null) {
                        $mrpCandidates[] = ['amount' => $parsed['amount'], 'start' => $match[1][1], 'generic' => true];
                    }
                }
            }
        }

        $skipLabel = '(?:cost(?:\s+price)?|purchase\s+price|dealer\s+price|buying\s+price|wholesale\s+price|margin|profit\s+margin|discount)';
        foreach ([
            '/(?<!\w)' . $skipLabel . '(?!\w)\s*[:\-]?\s*(' . $amount . ')/iu',
            '/(' . $amount . ')\s*(?<!\w)' . $skipLabel . '(?!\w)/iu',
        ] as $pattern) {
            preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $start = $match[0][1];
                $covered[] = [$start, $start + strlen($match[0][0])];
            }
        }

        $symbols = '₹$€£';
        $words = 'inr|rs\.?|rupees?|usd|eur|gbp|dollars?|euros?|pounds?';
        $number = '(\d+(?:,\d+)*(?:\.\d{1,2})?)';
        foreach ([
            '/(?:[' . $symbols . ']|\b(?:' . $words . ')(?!\w))\s*[:\-]?\s*' . $number . '/iu',
            '/' . $number . '\s*(?:[' . $symbols . ']|\b(?:' . $words . ')(?!\w)|\/-)/iu',
        ] as $pattern) {
            preg_match_all($pattern, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $start = $match[0][1];
                $end = $start + strlen($match[0][0]);
                if (self::overlaps($covered, $start, $end)) {
                    continue;
                }
                $covered[] = [$start, $end];
                $parsed = self::parse($match[1][0], true);
                if ($parsed !== null) {
                    $markerCandidates[] = ['amount' => $parsed['amount'], 'start' => $match[1][1]];
                }
            }
        }

        // A bare standalone number (e.g. "450") is treated as the price.
        if ($mrpCandidates === [] && $saleCandidates === [] && $marginCandidates === [] && $markerCandidates === []) {
            $bare = trim($raw);
            if (preg_match('/^\d+(?:\.\d{1,2})?$/', $bare) === 1) {
                $parsed = self::parse($bare, true);
                if ($parsed !== null) {
                    $markerCandidates[] = ['amount' => $parsed['amount'], 'start' => 0];
                }
            }
        }

        $mrpValues = self::distinctAmounts($mrpCandidates);
        $saleValues = self::distinctAmounts($saleCandidates);
        $markerValues = self::distinctAmounts($markerCandidates);
        $conflicts = [];
        $mrp = '';
        $source = 'none';

        if (count($mrpValues) === 1) {
            $mrp = $mrpValues[0];
            $genericOnly = $mrpCandidates !== [];
            foreach ($mrpCandidates as $candidate) {
                if (empty($candidate['generic'])) {
                    $genericOnly = false;
                    break;
                }
            }
            $source = $genericOnly ? 'generic_mrp' : 'labeled_mrp';
        } elseif (count($mrpValues) > 1) {
            $conflicts[] = 'multiple_mrp_labels';
            $source = 'conflict';
        } elseif (count($markerValues) === 1) {
            $mrp = $markerValues[0];
            $source = $saleValues !== [] ? 'unlabeled_mrp' : 'single_marker';
        } elseif (count($markerValues) === 2) {
            usort($markerValues, static fn (string $a, string $b): int => (float) $b <=> (float) $a);
            $mrp = $markerValues[0];
            $source = 'unlabeled_pair';
        } elseif (count($markerValues) > 2) {
            $conflicts[] = 'ambiguous_unlabeled_prices';
            $source = 'conflict';
        }

        $sale = $saleValues[0] ?? '';
        if ($sale === '' && count($markerValues) === 2) {
            $sale = $markerValues[1];
        }
        if ($mrp !== '' && $sale !== '' && (float) $sale >= (float) $mrp) {
            $conflicts[] = 'sale_not_below_mrp';
        }

        return [
            'mrp' => $mrp,
            'sale_price' => $sale,
            'margin' => self::distinctAmounts($marginCandidates)[0] ?? '',
            'source' => $source,
            'conflicts' => array_values(array_unique($conflicts)),
            'currency' => self::detectCurrency($raw),
        ];
    }

    private static function overlaps(array $covered, int $start, int $end): bool
    {
        foreach ($covered as $range) {
            if ($start < $range[1] && $end > $range[0]) {
                return true;
            }
        }

        return false;
    }

    private static function distinctAmounts(array $candidates): array
    {
        $amounts = [];
        $seen = [];
        foreach ($candidates as $candidate) {
            $key = number_format((float) $candidate['amount'], 2, '.', '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $amounts[] = $candidate['amount'];
        }

        return $amounts;
    }

    /**
     * The amount attached to a currency marker, on either side: "₹4,499",
     * "Rs. 1499/-", "INR 1,49,999.50", "1499 rupees", "$1,299.00".
     */
    private static function markerBoundAmount(string $raw): ?string
    {
        $symbols = '₹$€£';
        $words = 'inr|rs\.?|rupees?|usd|eur|gbp|dollars?|euros?|pounds?';
        $number = '(\d[\d,]*(?:\.\d{1,2})?)';

        $patterns = [
            // Marker first: ₹4,499 / Rs. 1499 / INR 1,49,999.50
            '/(?:[' . $symbols . ']|\b(?:' . $words . ')(?!\w))\s*[:\-]?\s*' . $number . '/iu',
            // Amount first: 1499 rupees / 1499/- / 250₹
            '/' . $number . '\s*(?:[' . $symbols . ']|\b(?:' . $words . ')(?!\w)|\/-)/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $raw, $m)) {
                $digits = str_replace(',', '', $m[1]);

                return $digits !== '' ? $digits : null;
            }
        }

        return null;
    }

    /** Detect the currency declared in a string, or '' when none is declared. */
    public static function detectCurrency(string $raw): string
    {
        if (preg_match('/₹|\binr\b|\brs\.?(?!\w)|\brupees?\b/iu', $raw)) {
            return 'INR';
        }
        if (preg_match('/\$|\busd\b|\bdollars?\b/iu', $raw)) {
            return 'USD';
        }
        if (preg_match('/€|\beur\b|\beuros?\b/iu', $raw)) {
            return 'EUR';
        }
        if (preg_match('/£|\bgbp\b|\bpounds?\b/iu', $raw)) {
            return 'GBP';
        }

        return '';
    }

    /**
     * Normalize an already-numeric amount to a WooCommerce-safe string.
     * "1499.00" -> "1499.00"; "1499" -> "1499"; rejects 0, negatives and junk.
     */
    public static function format(?string $numeric): ?string
    {
        $numeric = trim((string) $numeric);
        if ($numeric === '' || !preg_match('/^\d+(?:\.\d{1,2})?$/', $numeric)) {
            return null;
        }

        $float = (float) $numeric;
        if ($float <= 0 || $float > self::MAX_AMOUNT) {
            return null;
        }

        // Preserve the user's decimal precision, but strip pointless trailing
        // zeros only when the value is integral (1499.00 -> 1499).
        if (str_contains($numeric, '.')) {
            $trimmed = rtrim(rtrim($numeric, '0'), '.');
            if ($trimmed !== '' && !str_contains($trimmed, '.')) {
                return $trimmed;
            }
            // Re-pad to two decimals when there is a fractional part.
            return number_format($float, 2, '.', '');
        }

        return $numeric;
    }

    /**
     * Validate a regular/sale pair.
     *
     * @return array{mrp: string, sale: string, issues: array<int, string>}
     */
    public static function pair(?string $mrpRaw, ?string $saleRaw): array
    {
        $issues = [];
        $mrp = self::format((string) $mrpRaw) ?? '';
        $sale = self::format((string) $saleRaw) ?? '';

        if ($mrpRaw !== null && trim((string) $mrpRaw) !== '' && $mrp === '') {
            $issues[] = 'invalid_mrp';
            $mrp = '';
        }
        if ($saleRaw !== null && trim((string) $saleRaw) !== '' && $sale === '') {
            $issues[] = 'invalid_sale';
            $sale = '';
        }

        if ($mrp !== '' && $sale !== '') {
            if ((float) $sale >= (float) $mrp) {
                $issues[] = 'sale_not_below_mrp';
                $sale = '';
            }
        }

        return ['mrp' => $mrp, 'sale' => $sale, 'issues' => $issues];
    }

    /** Human-readable display, e.g. "₹1,499" (INR) without altering the stored value. */
    public static function display(string $amount, string $currency = 'INR'): string
    {
        $amount = trim($amount);
        if ($amount === '' || !is_numeric($amount)) {
            return '';
        }

        $symbol = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'][strtoupper($currency)] ?? '';
        $decimals = str_contains($amount, '.') ? 2 : 0;

        if (strtoupper($currency) === 'INR') {
            // Indian digit grouping: 1,49,999.50 (not 149,999.50).
            $plain = number_format((float) $amount, $decimals, '.', '');
            [$whole, $fraction] = array_pad(explode('.', $plain, 2), 2, '');
            $last3 = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            if ($rest !== '') {
                $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',';
            }
            $formatted = $rest . $last3 . ($fraction !== '' ? '.' . $fraction : '');
        } else {
            $formatted = number_format((float) $amount, $decimals, '.', ',');
        }

        return $symbol . $formatted . ($symbol !== '' ? '' : ' ' . strtoupper($currency));
    }
}
