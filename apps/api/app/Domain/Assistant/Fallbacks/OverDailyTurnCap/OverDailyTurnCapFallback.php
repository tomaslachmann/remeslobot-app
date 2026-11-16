<?php

namespace App\Domain\Assistant\Fallbacks\OverDailyTurnCap;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;

/**
 * Další tah zákazníka nad denním stropem téhož dne ({@see DailyTurnCap}, výjimka z invariantu, návrh §1.3):
 * model se nevolá a zákazník nedostane nic, šablonu předání už dostal. Řemeslník předání dostane jako u každé
 * zálohy, ať zpráva zákazníka nezůstane bez povšimnutí. Tah skončí jako hotový.
 */
final readonly class OverDailyTurnCapFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::OverDailyTurnCap;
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
