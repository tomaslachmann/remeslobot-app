<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnMode;

/**
 * Co režim udělal s koncem tahu ({@see TurnMode::finish()}): předal, co předat měl ({@see done()}),
 * předat to nemůže a tah skončí zálohou s důvodem ({@see fallBack()}), nebo odpověď vrátil Báře
 * s výtkou, ať ji napíše znovu ({@see retry()}, #923). Kolikrát vracet, rozhoduje režim
 * ({@see TurnEnd::$returned}); jádro pokračuje rozhovorem, podle režimu se nevětví a další pokusy drží
 * pevným stropem ({@see TurnLoop::MAX_RETURNED_ANSWERS}).
 */
final readonly class TurnFinish
{
    private function __construct(
        public ?FallbackReason $fallback = null,
        public ?string $retry = null,
    ) {}

    public static function done(): self
    {
        return new self;
    }

    public static function fallBack(FallbackReason $reason): self
    {
        return new self(fallback: $reason);
    }

    /** `$rebuke` dostane Bára jako další zprávu tahu: co v odpovědi neprošlo a jak ji napsat. */
    public static function retry(string $rebuke): self
    {
        return new self(retry: $rebuke);
    }
}
