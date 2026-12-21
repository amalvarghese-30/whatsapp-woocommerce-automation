<?php

declare(strict_types=1);

namespace App\Woo;

/**
 * Structured WooCommerce REST failure.
 *
 * The message stays short and safe to show to people. Machine-readable
 * details (status, transport, headers, body excerpt) live in context() so
 * they can be logged without leaking them into WhatsApp replies.
 */
final class WooRequestException extends \RuntimeException
{
    /** @param array<string, mixed> $context */
    public function __construct(
        string $message,
        private int $statusCode = 0,
        private bool $transport = false,
        private bool $ambiguous = false,
        private array $context = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function isTransport(): bool
    {
        return $this->transport;
    }

    /**
     * True when the request may have been processed even though we did not
     * receive a usable response: timeouts, connection drops, 5xx and 2xx
     * responses with an unreadable body.
     */
    public function isAmbiguous(): bool
    {
        return $this->ambiguous || $this->transport || $this->statusCode >= 500;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return $this->context;
    }
}
