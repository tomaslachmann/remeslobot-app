<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\Decisions\GateDecision;

/**
 * Rozhodnutí brány o jednom volání nástroje: jméno modulu rozhodnutí ({@see GateDecision}),
 * důvod a strop verdiktu s rozsahem (#344), pod kterým nástroj akce provede. V kroku tahu
 * `gate_decision` je všechno, takže obnovený tah ho nemusí brát znovu.
 *
 * Strop je vždy: rozhodnutí bez stropu (allowlist režimu, odmítnutí, brána nebo obal brány, který
 * strop nenastaví) dostane nejpřísnější ({@see VerdictCeiling::freeOnly()}, review #348 S1),
 * takže nástroj nikdy neběží bez stropu.
 */
final readonly class GateVerdict
{
    /** Strop verdiktu, pod kterým nástroj jedná (`Actions::run` odmítne akci přísnější nebo jiného zákazníka). */
    public VerdictCeiling $ceiling;

    public function __construct(
        public string $decision,
        /** Proč; u odmítnutí instruktivní text pro model. */
        public ?string $reason = null,
        /** `null` = brána strop nenastavila: platí nejpřísnější. */
        ?VerdictCeiling $ceiling = null,
    ) {
        $this->ceiling = $ceiling ?? VerdictCeiling::freeOnly();
    }
}
