<?php

namespace App\Domain\Assistant\Fallbacks\DailyTurnCap;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;

/**
 * První tah zákazníka nad denním stropem tahů ({@see DailyTurnCap}, výjimka z invariantu, návrh §1.3): model
 * se nevolá, zákazník dostane jednu šablonu předání a řemeslník předání. Tah udělal, co po stropu udělat má,
 * proto skončí jako hotový.
 */
final readonly class DailyTurnCapFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::DailyTurnCap;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}
