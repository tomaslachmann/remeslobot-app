<?php

namespace App\Domain\Assistant\Fallbacks\ResumeLimit;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;

/**
 * Tah převzal job víckrát než strop, ani když se `failed()` jobu nezavolal: tah skončí jako neúspěšný a místnost se uvolní.
 */
final readonly class ResumeLimitFallback implements TurnFallback
{
    public const string NAME = 'resume_limit';

    public function name(): string
    {
        return self::NAME;
    }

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
