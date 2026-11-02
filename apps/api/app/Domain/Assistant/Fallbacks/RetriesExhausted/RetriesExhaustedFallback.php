<?php

namespace App\Domain\Assistant\Fallbacks\RetriesExhausted;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Job tahu vyčerpal pokusy: tah skončí jako neúspěšný a řemeslník se dozví, co zůstalo nevyřízené.
 */
final readonly class RetriesExhaustedFallback implements TurnFallback
{
    public const string NAME = 'retries_exhausted';

    public function name(): string
    {
        return self::NAME;
    }

    public function reason(): FallbackReason
    {
        return FallbackReason::RetriesExhausted;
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
