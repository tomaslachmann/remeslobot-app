<?php

namespace App\Domain\Assistant\Fallbacks\InputsGone;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Vstupy tahu už nejsou (výmaz, smazaná místnost): není komu odpovídat, tah skončí jako neúspěšný bez zprávy zákazníkovi.
 */
final readonly class InputsGoneFallback implements TurnFallback
{
    public const string NAME = 'inputs_gone';

    public function name(): string
    {
        return self::NAME;
    }

    public function reason(): FallbackReason
    {
        return FallbackReason::InputsGone;
    }

    public function failed(): bool
    {
        return true;
    }

    public function tellsCustomer(): bool
    {
        return false;
    }
}
