<?php

namespace App\Domain\Assistant\Fallbacks\UnrecoverableRecord;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Rozpracovaný tah nejde obnovit (záznam volání chybí, kodek ho nepřečte): tah naslepo nepokračuje a skončí jako neúspěšný.
 */
final readonly class UnrecoverableRecordFallback implements TurnFallback
{
    public const string NAME = 'unrecoverable_record';

    public function name(): string
    {
        return self::NAME;
    }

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
