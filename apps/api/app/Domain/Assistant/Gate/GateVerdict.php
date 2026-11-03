<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Assistant\Decisions\GateDecision;

/**
 * Rozhodnutí brány o jednom volání nástroje: jméno modulu rozhodnutí ({@see GateDecision})
 * a důvod. V kroku tahu `gate_decision` je obojí, takže obnovený tah ho nemusí brát znovu.
 */
final readonly class GateVerdict
{
    public function __construct(
        public string $decision,
        /** Proč; u odmítnutí instruktivní text pro model. */
        public ?string $reason = null,
    ) {}
}
