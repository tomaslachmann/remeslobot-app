<?php

namespace App\Domain\Subscriptions\Trial;

use Carbon\CarbonImmutable;

/**
 * Zkušební období (CONTEXT: Zkušební období): měsíc zdarma s limitem 30 minut hovorů, které
 * parťák vyřídí (vize §9, spec #1). Jeho konec převádí firmu do úsporného režimu (#316).
 */
final class Trial
{
    public const int MINUTES = 30;

    /** Konec zkušebního období, které začíná v `$start` (kalendářní měsíc v pásmu `$start`). */
    public static function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addMonthNoOverflow();
    }
}
