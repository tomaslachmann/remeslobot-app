<?php

namespace App\Domain\Subscriptions\Trial;

use App\Domain\Subscriptions\CalendarMonth;
use Carbon\CarbonImmutable;

/**
 * Zkušební období (CONTEXT: Zkušební období): měsíc zdarma s limitem 30 minut hovorů, které
 * parťák vyřídí (vize §9 pro veřejný launch, spec #1). Jeho konec převádí firmu do úsporného
 * režimu (#316).
 */
final class Trial
{
    public const int MINUTES = 30;

    /** Konec zkušebního období, které začíná v `$start`: jeden kalendářní měsíc. */
    public static function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return CalendarMonth::after($start);
    }
}
