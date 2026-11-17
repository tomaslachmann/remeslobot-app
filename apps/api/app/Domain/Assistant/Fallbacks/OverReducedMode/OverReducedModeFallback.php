<?php

namespace App\Domain\Assistant\Fallbacks\OverReducedMode;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Skips\ReducedMode\ReducedModeSkip;

/**
 * Další tah zákazníka téhož dne v úsporném režimu nebo nad tvrdým stropem útraty ({@see ReducedModeSkip}, #1121):
 * model se nevolá a zákazník nedostane nic, potvrzení příjmu už dnes dostal (zakladatel 17. 11. 2026: „Jednou za
 * den (Recommended)“). Řemeslník předání dostane jako u každé zálohy, ať zpráva zákazníka nezůstane bez povšimnutí.
 * Tah skončí jako hotový.
 */
final readonly class OverReducedModeFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::OverReducedMode;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return false;
    }
}
