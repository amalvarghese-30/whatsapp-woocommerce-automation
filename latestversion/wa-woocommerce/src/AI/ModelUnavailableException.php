<?php

declare(strict_types=1);

namespace App\AI;

/**
 * Thrown when a model is temporarily unavailable (overloaded / server error)
 * so the analyzer can transparently fall back to the next configured model.
 */
final class ModelUnavailableException extends \RuntimeException
{
}
