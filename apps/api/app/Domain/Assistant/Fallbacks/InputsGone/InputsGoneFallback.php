<?php

namespace App\Domain\Assistant\Fallbacks\InputsGone;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Vstupy tahu už nejsou (výmaz, smazaná místnost): není komu odpovídat, tah skončí jako neúspěšný bez zprávy zákazníkovi.
 */
final readonly class InputsGoneFallback extends FallbackModule
{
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
