<?php

namespace App\Domain\Assistant\Fallbacks\ContactPerson;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;
use App\Domain\Assistant\Skips\ContactPerson\ContactPersonSkip;

/**
 * Píše kontaktní osoba v místnosti zákazníka ({@see ContactPersonSkip}, #137): model se nevolá, ona dostane šablonu
 * předání a řemeslník předání. Tah udělal, co udělat má, proto skončí jako hotový.
 */
final readonly class ContactPersonFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::ContactPerson;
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
