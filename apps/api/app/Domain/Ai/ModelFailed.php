<?php

namespace App\Domain\Ai;

use RuntimeException;
use Throwable;

/**
 * Volání modelu selhalo (síť, poskytovatel, chybná konfigurace, v tahu i nezaznamenané volání).
 * Odmítnutí modelem není selhání, to je {@see StopReason::Refused}.
 */
final class ModelFailed extends RuntimeException
{
    public ?string $callId = null;

    public function recordedAs(string $callId): self
    {
        $failure = new self($this->getMessage(), previous: $this->getPrevious());
        $failure->callId = $callId;

        return $failure;
    }

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }
}
