<?php

declare(strict_types=1);

namespace App\Webhook;

final class Signature
{
    /**
     * Verify Meta's X-Hub-Signature-256 header against the raw request body.
     * When $appSecret is empty, verification is considered disabled (returns true)
     * so local development without an app secret still works.
     */
    public static function verify(string $rawBody, string $header, string $appSecret): bool
    {
        if ($appSecret === '') {
            return true;
        }

        if ($header === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        return hash_equals($expected, $header);
    }
}
