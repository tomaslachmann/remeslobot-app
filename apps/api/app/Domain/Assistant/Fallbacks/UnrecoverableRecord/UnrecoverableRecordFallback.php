<?php

namespace App\Domain\Assistant\Fallbacks\UnrecoverableRecord;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Rozpracovaný tah nejde obnovit (záznam volání chybí, kodek ho nepřečte): tah naslepo nepokračuje a skončí jako neúspěšný.
 */
final readonly class UnrecoverableRecordFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::UnrecoverableRecord;
    }

    public function failed(): bool
    {
        return true;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}
