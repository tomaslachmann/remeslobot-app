<?php

namespace App\Domain\Assistant\Gate\Source;

use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Sources\TurnSources;

/**
 * Krok brány podle zdroje tahu ({@see TurnSources}): co tah smí, říká jeho zdroj podle podnětu. Rozhoduje
 * podnět tahu, ne vazba na návrh: navazující tah s chybějící vazbou nic nepustí. Podnět bez modulu je
 * chyba registrace, ne propuštění.
 */
final readonly class SourceStep implements GateStep
{
    public function __construct(private TurnSources $sources) {}

    public function name(): string
    {
        return 'turn_source';
    }

    public function decide(GateCall $call): StepVerdict
    {
        $refusal = $this->sources->of($call->turn)->refusal($call->tool());

        return $refusal === null ? StepVerdict::pass() : StepVerdict::reject($refusal);
    }
}
