<?php

declare(strict_types=1);

namespace App\Webhook;

/**
 * Signed, expiring links to the hosted category picker.
 *
 * The picker page is public, so the token is the only proof that a request
 * belongs to a real WhatsApp conversation. It carries the sender and an expiry
 * and is signed with HMAC-SHA256: the page can read who it is for, but the
 * payload cannot be forged or edited.
 */
final class PickerLink
{
    public static function issue(string $from, string $secret, int $ttlSeconds = 3600): string
    {
        $payload = self::encode((string) json_encode([
            'p' => $from,
            'e' => time() + max(60, $ttlSeconds),
        ]));

        return $payload . '.' . self::sign($payload, $secret);
    }

    /**
     * @return array{from: string, expires: int}|null null when forged, malformed or expired
     */
    public static function verify(string $token, string $secret): ?array
    {
        $result = self::inspect($token, $secret);

        return $result['ok'] ? ['from' => $result['from'], 'expires' => $result['expires']] : null;
    }

    /**
     * Same check as verify(), but says why a token was rejected so the page can
     * tell "expired" apart from "forged".
     *
     * @return array{ok: bool, reason: string, from: string, expires: int}
     */
    public static function inspect(string $token, string $secret): array
    {
        $fail = static fn (string $reason): array => [
            'ok' => false,
            'reason' => $reason,
            'from' => '',
            'expires' => 0,
        ];

        if ($secret === '' || $token === '') {
            return $fail('invalid');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return $fail('invalid');
        }

        [$payload, $signature] = $parts;
        if (!hash_equals(self::sign($payload, $secret), $signature)) {
            return $fail('invalid');
        }

        $data = json_decode(self::decode($payload), true);
        if (!is_array($data) || !isset($data['p'], $data['e'])) {
            return $fail('invalid');
        }

        $from = (string) $data['p'];
        if ($from === '' || preg_match('/^\d{6,20}$/', $from) !== 1) {
            return $fail('invalid');
        }

        $expires = (int) $data['e'];
        if ($expires > 0 && time() > $expires) {
            return $fail('expired');
        }

        return ['ok' => true, 'reason' => 'ok', 'from' => $from, 'expires' => $expires];
    }

    private static function sign(string $payload, string $secret): string
    {
        return self::encode(hash_hmac('sha256', $payload, $secret, true));
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function decode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);

        return (string) base64_decode($padded, true);
    }
}
