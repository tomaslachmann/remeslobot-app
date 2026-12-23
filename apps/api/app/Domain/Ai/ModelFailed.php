<?php

namespace App\Domain\Ai;

use RuntimeException;
use Throwable;

/**
 * Volání modelu selhalo (síť, poskytovatel, chybná konfigurace, v tahu i nezaznamenané volání).
 * Odmítnutí modelem není selhání, to je {@see StopReason::Refused}.
 *
 * `$unavailable` říká, že model teď neodpovídá (výpadek poskytovatele nebo sítě, #83) a totéž volání později projít
 * může: kdo volá, smí počkat a zkusit to znovu, místo aby věc vzdal. Chybná konfigurace ani odmítnutý request to nejsou.
 */
final class ModelFailed extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly ?string $callId = null, public readonly bool $unavailable = false)
    {
        parent::__construct($message, $code, $previous);
    }

    public function recordedAs(string $callId): self
    {
        return new self($this->getMessage(), $this->getCode(), $this->getPrevious(), $callId, $this->unavailable);
    }

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }

    /** Model teď neodpovídá: výpadek, po kterém má smysl počkat. */
    public static function unavailable(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous, unavailable: true);
    }
}
