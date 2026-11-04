<?php

namespace App\Domain\Assistant\Gate\ModeAllowlist;

use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;

/**
 * Krok brány podle režimu (sloupec režimu tabulky, návrh §2.3, bod 1): pustí jen nástroj, který
 * režim tahu má; cokoli jiného odmítne. V režimech zákazníka tak nástroje peněz, ceníku, pravidel,
 * samostatnosti ani paměti o řemeslníkovi neexistují (návrh §5).
 */
final readonly class ModeAllowlistStep implements GateStep
{
    public function name(): string
    {
        return 'mode_allowlist';
    }

    public function decide(GateCall $call): StepVerdict
    {
        return $call->tool !== null && in_array($call->turn->mode, $call->tool->modes(), true)
            ? StepVerdict::pass()
            : StepVerdict::reject("Nástroj {$call->call->name} tu nemáš. Pokračuj bez něj.");
    }
}
