<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\Decisions\GateDecision;

/**
 * Rozhodnutí brány o jednom volání nástroje: jméno modulu rozhodnutí ({@see GateDecision}),
 * důvod a strop verdiktu s rozsahem (#344), pod kterým nástroj akce provede. V kroku tahu
 * `gate_decision` je všechno, takže obnovený tah ho nemusí brát znovu.
 */
final readonly class GateVerdict
{
    public function __construct(
        public string $decision,
        /** Proč; u odmítnutí instruktivní text pro model. */
        public ?string $reason = null,
        /**
         * Strop verdiktu, pod kterým nástroj jedná (`Actions::run` odmítne akci přísnější nebo
         * jiného zákazníka); `null` = nástroj se neprovede, nebo brána strop nenastavuje.
         */
        public ?VerdictCeiling $ceiling = null,
    ) {}
}
