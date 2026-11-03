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
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly ?string $callId = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public function recordedAs(string $callId): self
    {
        return new self($this->getMessage(), $this->getCode(), $this->getPrevious(), $callId);
    }

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }
}
