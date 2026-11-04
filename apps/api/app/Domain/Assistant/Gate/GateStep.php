<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\Named;

/**
 * Jeden sloupec tabulky brány (návrh §1.4, §2.3): režim, rozsah zákazníka, třída rizika
 * se samostatností, scénář. Modul v podsložce `Gate/<Krok>` registrovaný pod
 * {@see AssistantServiceProvider::GATE_STEPS} v pořadí, ve kterém se ptá. Tabulka vezme
 * nejpřísnější rozhodnutí kroků; po odmítnutí se další krok neptá.
 */
interface GateStep extends Named
{
    public function decide(GateCall $call): StepVerdict;
}
