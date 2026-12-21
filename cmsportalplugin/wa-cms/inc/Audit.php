<?php

declare(strict_types=1);

namespace WACMS;

final class Audit
{

    public static function query(array $args = []): array
    {
        global $wpdb;

        $table = Database::eventsTable();
        $where = ['1=1'];
        $params = [];
        $ref = strtoupper(trim((string) ($args['ref'] ?? '')));
        if ($ref !== '') {
            $where[] = 'ref = %s';
            $params[] = $ref;
        }
        $action = sanitize_key((string) ($args['action'] ?? ''));
        if ($action !== '') {
            $where[] = 'action = %s';
            $params[] = $action;
        }
        $actor = mb_substr(sanitize_text_field((string) ($args['actor'] ?? '')), 0, 128);
        if ($actor !== '') {
            $where[] = 'actor = %s';
            $params[] = $actor;
        }
        $from = self::date((string) ($args['date_from'] ?? ''));
        if ($from !== '') {
            $where[] = 'created_at >= %s';
            $params[] = $from;
        }
        $to = self::date((string) ($args['date_to'] ?? ''));
        if ($to !== '') {
            $where[] = 'created_at <= %s';
            $params[] = $to . ' 23:59:59';
        }
        $clause = implode(' AND ', $where);
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $clause, $params));
        $perPage = min(200, max(1, (int) ($args['per_page'] ?? 30)));
        $paged = max(1, (int) ($args['paged'] ?? 1));
        $offset = ($paged - 1) * $perPage;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . $table . ' WHERE ' . $clause . ' ORDER BY id DESC LIMIT %d OFFSET %d',
            array_merge($params, [$perPage, $offset])
        ), ARRAY_A);

        return [
            'rows' => is_array($rows) ? $rows : [],
            'total' => $total,
        ];
    }

    public static function event(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Database::eventsTable() . ' WHERE id = %d LIMIT 1', $id), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public static function actions(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results('SELECT action, COUNT(*) AS total FROM ' . Database::eventsTable() . ' GROUP BY action ORDER BY action ASC', ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    public static function prune(?int $days = null): int
    {
        global $wpdb;

        $retention = $days ?? Settings::get()['audit_retention'];
        if ($retention <= 0) {
            return 0;
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - $retention * DAY_IN_SECONDS);

        return (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . Database::eventsTable() . ' WHERE created_at < %s', $cutoff));
    }

    private static function date(string $value): string
    {
        $value = trim($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }
}
