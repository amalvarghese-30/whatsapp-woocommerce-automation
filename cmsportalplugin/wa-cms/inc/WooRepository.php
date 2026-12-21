<?php

declare(strict_types=1);

namespace WACMS;

final class WooRepository
{
    private const CATEGORIES_KEY = 'wa_cms_woo_categories';
    private const TAGS_KEY = 'wa_cms_woo_tags';
    private const TTL = 21600;

    public static function baseUrl(): string
    {
        $url = trim((string) (defined('WA_CMS_WOO_URL') ? WA_CMS_WOO_URL : ''));
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme === 'https') {
            return rtrim($url, '/');
        }
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return rtrim($url, '/');
        }

        return '';
    }

    public static function categories(bool $refresh = false): array
    {
        $cached = $refresh ? false : get_transient(self::CATEGORIES_KEY);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }
        $rows = self::fetch('products/categories');
        if ($rows === []) {
            return is_array($cached) ? $cached : [];
        }
        $flat = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $flat[$id] = [
                'id' => $id,
                'name' => self::decode((string) ($row['name'] ?? '')),
                'parent' => (int) ($row['parent'] ?? 0),
                'label' => '',
            ];
        }
        foreach ($flat as $id => $row) {
            $path = [];
            $cursor = $id;
            $guard = 0;
            while ($cursor > 0 && isset($flat[$cursor]) && $guard++ < 20) {
                array_unshift($path, $flat[$cursor]['name']);
                $cursor = $flat[$cursor]['parent'];
            }
            $flat[$id]['label'] = implode(' > ', $path);
        }
        uasort($flat, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $result = array_values($flat);
        if ($result !== []) {
            set_transient(self::CATEGORIES_KEY, $result, self::TTL);
        }

        return $result;
    }

    public static function tags(bool $refresh = false): array
    {
        $cached = $refresh ? false : get_transient(self::TAGS_KEY);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }
        $rows = self::fetch('products/tags');
        $result = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $name = self::decode((string) ($row['name'] ?? ''));
            if ($id <= 0 || $name === '') {
                continue;
            }
            $result[$id] = [
                'id' => $id,
                'name' => $name,
                'slug' => (string) ($row['slug'] ?? ''),
                'count' => (int) ($row['count'] ?? 0),
            ];
        }
        uasort($result, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $result = array_values($result);
        if ($result !== []) {
            set_transient(self::TAGS_KEY, $result, self::TTL);
        }

        return is_array($cached) ? $cached : $result;
    }

    public static function categoryOptions(): array
    {
        $options = [];
        foreach (self::categories() as $row) {
            $options[(int) $row['id']] = (string) $row['label'];
        }

        return $options;
    }

    public static function tagOptions(): array
    {
        $options = [];
        foreach (self::tags() as $row) {
            $options[(int) $row['id']] = (string) $row['name'];
        }

        return $options;
    }

    public static function categoryLabel(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        foreach (self::categories() as $row) {
            if ((int) $row['id'] === $id) {
                return (string) $row['label'];
            }
        }

        return '';
    }

    public static function tagNames(array $ids): array
    {
        $wanted = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($wanted === []) {
            return [];
        }
        $names = [];
        foreach (self::tags() as $row) {
            if (in_array((int) $row['id'], $wanted, true)) {
                $names[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $names;
    }

    public static function flush(): void
    {
        delete_transient(self::CATEGORIES_KEY);
        delete_transient(self::TAGS_KEY);
    }

    private static function fetch(string $path): array
    {
        $base = self::baseUrl();
        if ($base === '') {
            return [];
        }
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Basic ' . base64_encode(
                (string) (defined('WA_CMS_WOO_KEY') ? WA_CMS_WOO_KEY : '')
                . ':' . (string) (defined('WA_CMS_WOO_SECRET') ? WA_CMS_WOO_SECRET : '')
            ),
        ];
        $rows = [];
        for ($page = 1; $page <= 20; $page++) {
            $url = add_query_arg([
                'per_page' => 100,
                'page' => $page,
                'orderby' => 'name',
                'order' => 'asc',
            ], $base . '/wp-json/wc/v3/' . $path);
            $response = wp_remote_get($url, ['headers' => $headers, 'timeout' => 20]);
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                break;
            }
            $batch = json_decode(wp_remote_retrieve_body($response), true);
            if (!is_array($batch)) {
                break;
            }
            foreach ($batch as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            if (count($batch) < 100) {
                break;
            }
        }

        return $rows;
    }

    private static function decode(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
