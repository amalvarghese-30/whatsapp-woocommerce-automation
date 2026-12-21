<?php

declare(strict_types=1);

namespace App\Webhook;

/**
 * Authorization for the cron/tick endpoint.
 *
 * The tick worker can trigger real AI calls (and therefore spend), so it must
 * be disabled unless TICK_TOKEN is configured and the caller presents it.
 * An empty expected token always denies.
 */
final class TickAuth
{
    public static function authorize(?string $provided, string $expected): bool
    {
        $expected = trim($expected);
        if ($expected === '') {
            return false;
        }

        return is_string($provided)
            && $provided !== ''
            && hash_equals($expected, $provided);
    }
}
