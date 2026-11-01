<?php

namespace App\Domain\Ai;

use RuntimeException;
use Throwable;

/**
 * Volání modelu selhalo (síť, poskytovatel, chybná konfigurace). Odmítnutí modelem není selhání,
 * to je {@see StopReason::Refusal}.
 */
final class ModelFailed extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }
}
