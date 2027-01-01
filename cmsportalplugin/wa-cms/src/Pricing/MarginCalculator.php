<?php

declare(strict_types=1);

namespace App\Pricing;

final class MarginCalculator
{
    /**
     * Exact category-ID -> margin (₹) table from the client's official margin sheet.
     * Excludes ID 784 (Designer Flip-Flop = 59) and ID 328 (Kids = 24) which look like
     * product counts rather than margins; those fall back to text/global rules.
     */
    private const CATEGORY_MARGINS = [
        272 => 500, // Bags
        273 => 500, // Bags > Backpack
        276 => 500, // Bags > Clutch
        464 => 500, // Bags > Duffle Bag
        732 => 500, // Bags > Generic Bags
        277 => 500, // Bags > Hand Bag
        275 => 500, // Bags > Laptop Bag
        745 => 500, // Bags > Men's Sling Bag
        827 => 1000, // Bags > Trolley Bag
        274 => 500, // Bags > Women Sling bag
        1045 => 500, // Bags > Women's Wallet
        744 => 500, // Belt Wallet Combo
        867 => 1000, // Couple Watches
        725 => 500, // Crocs
        318 => 400, // Customized
        752 => 2000, // Designer
        1157 => 2000, // Designer > Designer Ladies Watches
        856 => 500, // Designer > Designer Loafers
        785 => 2000, // Designer > Designer Mens Watches
        786 => 1000, // Designer > Designer Shoes
        49 => 600, // Electronics
        55 => 600, // Electronics > Airpods
        106 => 300, // Electronics > Bluetooth Earphones
        61 => 400, // Electronics > Cigarette Lighter
        56 => 400, // Electronics > Ear buds
        324 => 400, // Electronics > Electronic Combo
        729 => 600, // Electronics > Gadgets
        51 => 500, // Electronics > Headphones
        63 => 400, // Electronics > Home Accessories
        826 => 2000, // Electronics > Home Accessories > Bicycle
        730 => 200, // Electronics > Home Accessories > Key Chains
        1043 => 300, // Electronics > Home Accessories > Kids Accessories
        728 => 2000, // Electronics > Home Accessories > Wall Clock
        50 => 300, // Electronics > Mobile Cases
        731 => 1000, // Electronics > Mobile Phone
        59 => 600, // Electronics > Mobile Phone Accessories
        57 => 600, // Electronics > Smart Watch
        58 => 600, // Electronics > Smart bands
        52 => 600, // Electronics > Speakers
        60 => 400, // Electronics > Vapes
        54 => 400, // Electronics > Wired Earphones
        325 => 400, // Homepage
        326 => 400, // Homepage influencer
        329 => 400, // Kids > Boy
        330 => 400, // Kids > Footwear
        331 => 400, // Kids > Girl
        631 => 400, // Kids > Kid's Watches
        30 => 400, // Mens
        271 => 400, // Mens > Belts
        68 => 200, // Mens > Clothing
        82 => 200, // Mens > Clothing > Bottom
        89 => 200, // Mens > Clothing > Bottom > Boxer
        88 => 200, // Mens > Clothing > Bottom > Formal Pant's
        87 => 200, // Mens > Clothing > Bottom > Jeans
        90 => 200, // Mens > Clothing > Bottom > Trackpant
        514 => 200, // Mens > Clothing > Bottom > Tracksuit
        91 => 200, // Mens > Clothing > Bottom > Unisex Socks
        81 => 200, // Mens > Clothing > Men's Top Wear
        266 => 200, // Mens > Clothing > Men's Top Wear > Hoodie
        86 => 400, // Mens > Clothing > Men's Top Wear > Jacket
        989 => 400, // Mens > Clothing > Men's Top Wear > Men's Formal Top
        84 => 400, // Mens > Clothing > Men's Top Wear > Men's Kurta
        268 => 200, // Mens > Clothing > Men's Top Wear > Sendo
        85 => 200, // Mens > Clothing > Men's Top Wear > Shirts
        267 => 100, // Mens > Clothing > Men's Top Wear > Sweatshirt
        83 => 300, // Mens > Clothing > Men's Top Wear > T-Shirts
        71 => 300, // Mens > Fashion Accessories
        265 => 500, // Mens > Fashion Accessories > Bracelet
        524 => 600, // Mens > Fashion Accessories > Cufflinks
        66 => 500, // Mens > Footwear
        900 => 500, // Mens > Footwear > Boots
        78 => 500, // Mens > Footwear > Flip - Flop
        76 => 500, // Mens > Footwear > Formal Shoes
        79 => 500, // Mens > Footwear > Loafers
        75 => 600, // Mens > Footwear > Men's Shoes
        72 => 300, // Mens > Men's Caps
        270 => 500, // Mens > Men's Frames
        73 => 500, // Mens > Mens Perfume
        70 => 500, // Mens > Mens Sunglasses
        69 => 1000, // Mens > Mens Watches
        65 => 700, // Mens > Pens
        269 => 500, // Mens > Wallets
        321 => 500, // Mens > Wallets > Card Holder
        319 => 500, // Mens > Wallets > Long Wallet
        322 => 500, // Mens > Wallets > Money Clipper
        843 => 600, // Watch Cases
        37 => 300, // Womens
        288 => 300, // Womens > Accessories
        646 => 300, // Womens > Belts
        98 => 500, // Womens > Clothing
        279 => 500, // Womens > Clothing > Dress
        516 => 500, // Womens > Clothing > Jacket
        517 => 500, // Womens > Clothing > Jeans
        285 => 500, // Womens > Clothing > Joggers
        283 => 500, // Womens > Clothing > Kurtis
        1044 => 500, // Womens > Clothing > Lower
        518 => 500, // Womens > Clothing > Nighty
        519 => 500, // Womens > Clothing > One Piece
        520 => 500, // Womens > Clothing > Party Wear
        282 => 500, // Womens > Clothing > Saree
        280 => 200, // Womens > Clothing > Skirts
        278 => 200, // Womens > Clothing > Top
        284 => 200, // Womens > Clothing > Track Suit
        281 => 200, // Womens > Clothing > Trousers
        287 => 200, // Womens > Cosmetic - Makeup
        96 => 350, // Womens > Footwear
        521 => 350, // Womens > Footwear > Flats
        523 => 350, // Womens > Footwear > Heels
        522 => 600, // Womens > Footwear > Women's Shoes
        101 => 200, // Womens > Jewellery
        290 => 200, // Womens > Jewellery > Anklets
        104 => 200, // Womens > Jewellery > Bracelet
        103 => 200, // Womens > Jewellery > Earrings
        847 => 500, // Womens > Jewellery > Fashion Jewellery
        105 => 200, // Womens > Jewellery > Necklace
        102 => 200, // Womens > Jewellery > Ring
        286 => 500, // Womens > Ladies Perfume
        800 => 500, // Womens > Ladies Perfume > Perfume Combo
        801 => 500, // Womens > Ladies Perfume > Perfume Gift Set
        99 => 500, // Womens > Ladies Sunglasses
        100 => 700, // Womens > Ladies Watches
        515 => 350, // Womens > Stoles
        289 => 250, // Womens > Women's Caps
        323 => 500, // Womens > Women's Frames
    ];

    public static function forCategoryId(int $categoryId): ?int
    {
        if ($categoryId <= 0) {
            return null;
        }
        $margin = self::CATEGORY_MARGINS[$categoryId] ?? null;

        return $margin !== null && $margin > 0 ? (int) $margin : null;
    }

    private const RULES = [
        ['terms' => ['ray ban', 'rayban', 'okley', 'oakley'], 'margin' => 500],
        ['terms' => ['hype watch', 'hype'], 'margin' => 2000],
        ['terms' => ['karan watch studio', 'karan', 'watch studio'], 'margin' => 2000],
        ['terms' => ['nawaz 18 mj', 'nawaz', 'wall clock'], 'margin' => 2000],
        ['terms' => ['ak trending'], 'margin' => 390],
        ['terms' => ['bci reseller'], 'margin' => 350],
        ['terms' => ['babu oh'], 'margin' => 700],
        ['terms' => ['param 9', 'loafers'], 'margin' => 500],
        ['terms' => ['vasu wallet', 'vasu'], 'margin' => 180],
        ['terms' => ['rashid'], 'margin' => 320],
        ['terms' => ['tabrez'], 'margin' => 700],
        ['terms' => ['united bags'], 'margin' => 500],
        ['terms' => ['premium bags adda', 'bags adda'], 'margin' => 500],
        ['terms' => ['open store'], 'margin' => 2000],
        ['terms' => ['rv keychain', 'rv keychains'], 'margin' => 200],
        ['terms' => ['cap4u', 'cap 4 u', 'caps', 'cap'], 'margin' => 300],
        ['terms' => ['garment', 'garments', 'dress', 'maxi', 'kurta', 'shirt', 't shirt', 'jeans', 'trouser'], 'margin' => 300],
        ['terms' => ['electronic', 'electronics', 'gadget', 'gadgets'], 'margin' => 600],
        ['terms' => ['ladies bag', 'lady bag', 'hand bag', 'sling bag', 'ladies purse', 'duffle bag', 'laptop bag', 'bags'], 'margin' => 500],
        ['terms' => ['trolley bag'], 'margin' => 1000],
        ['terms' => ['perfume'], 'margin' => 500],
        ['terms' => ["ladie s shoes", 'ladies shoes', "women s shoes", 'women shoes'], 'margin' => 600],
        ['terms' => ['crocs'], 'margin' => 500],
        ['terms' => ["men s shoes", 'mens shoes', 'men shoes'], 'margin' => 600],
        ['terms' => ['watch', 'watches'], 'margin' => 1000],
        ['terms' => ['belt', 'belts'], 'margin' => 400],
        ['terms' => ['wallet', 'wallets'], 'margin' => 500],
        ['terms' => ['sunglasses', 'sun glasses'], 'margin' => 500],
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
