<?php

namespace App\Domain\Assistant\Fallbacks\ResumeLimit;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Tah převzal job víckrát než strop, ani když se `failed()` jobu nezavolal: tah skončí jako neúspěšný a místnost se uvolní.
 */
final readonly class ResumeLimitFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::ResumeLimit;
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
