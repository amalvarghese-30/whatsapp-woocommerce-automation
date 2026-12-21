<?php

declare(strict_types=1);

namespace WACMS;

final class Versions
{
    public const TITLE = 'title';
    public const DESCRIPTION = 'description';

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'wa_cms_content_versions';
    }

    public static function save(string $ref, string $field, string $value, string $source = 'manual', ?string $actor = null): ?array
    {
        global $wpdb;

        $field = self::field($field);
        if ($field === '' || self::get($ref, $field, self::current($ref, $field) + 1) !== null) {
            return self::latest($ref, $field);
        }
        $version = self::current($ref, $field) + 1;
        $result = $wpdb->insert(self::table(), [
            'ref' => $ref,
            'field' => $field,
            'version' => $version,
            'value' => $value,
            'source' => mb_substr($source, 0, 64),
            'actor' => mb_substr(self::actor($actor), 0, 128),
            'created_at' => current_time('mysql'),
        ]);
        if ($result === false) {
            return self::latest($ref, $field);
        }
        Database::update($ref, [$field . '_version' => $version]);

        return self::get($ref, $field, $version);
    }

    public static function current(string $ref, string $field): int
    {
        global $wpdb;

        $field = self::field($field);
        if ($field === '') {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT version FROM ' . self::table() . ' WHERE ref = %s AND field = %s ORDER BY version DESC LIMIT 1',
            $ref,
            $field
        ));
    }

    public static function all(string $ref, string $field = ''): array
    {
        global $wpdb;

        $sql = 'SELECT * FROM ' . self::table() . ' WHERE ref = %s';
        $params = [$ref];
        if (self::field($field) !== '') {
            $sql .= ' AND field = %s';
            $params[] = self::field($field);
        }
        $sql .= ' ORDER BY field ASC, version DESC LIMIT 200';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public static function get(string $ref, string $field, int $version): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE ref = %s AND field = %s AND version = %d LIMIT 1',
            $ref,
            self::field($field),
            $version
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public static function latest(string $ref, string $field): ?array
    {
        $version = self::current($ref, $field);

        return $version > 0 ? self::get($ref, $field, $version) : null;
    }

    public static function restore(string $ref, string $field, int $version, ?string $actor = null): ?array
    {
        $source = self::get($ref, $field, $version);
        if ($source === null) {
            return null;
        }
        $restored = self::save($ref, $field, (string) $source['value'], 'restore:v' . $version, $actor);
        if ($restored !== null) {
            Database::log($ref, 'version_restored', $field . ' v' . $version . ' restored as v' . (string) ($restored['version'] ?? '?'));
        }

        return $restored;
    }

    private static function field(string $field): string
    {
        return in_array($field, [self::TITLE, self::DESCRIPTION], true) ? $field : '';
    }

    private static function actor(?string $actor): string
    {
        if ($actor !== null && $actor !== '') {
            return $actor;
        }

        return is_admin() && function_exists('wp_get_current_user') ? (string) wp_get_current_user()->user_login : 'system';
    }
}
