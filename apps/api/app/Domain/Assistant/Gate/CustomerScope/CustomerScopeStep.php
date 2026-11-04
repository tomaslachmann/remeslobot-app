<?php

namespace App\Domain\Assistant\Gate\CustomerScope;

use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Krok brány podle rozsahu zákazníka (#344, review #348 S2): rozsah dává režim
 * ({@see TurnMode::scope()}), ne nástroj. V rozhovoru se zákazníkem B volání, o kterém nástroj
 * tvrdí zákazníka A ({@see TurnTool::person()}, z agregátu podle argumentu modelu), odmítne.
 */
final readonly class CustomerScopeStep implements GateStep
{
    public const string OTHER_CUSTOMER = 'Tohle se týká jiného zákazníka, než se kterým mluvíš. Pokračuj bez toho.';

    public function name(): string
    {
        return 'customer_scope';
    }

    public function decide(GateCall $call): StepVerdict
    {
        return $call->scope()->admits($call->claimed()) ? StepVerdict::pass() : StepVerdict::reject(self::OTHER_CUSTOMER);
    }
}
