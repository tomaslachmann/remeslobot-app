<?php

namespace App\Domain\Subscriptions;

use Carbon\CarbonImmutable;

/**
 * Kalendářní měsíc předplatného: stejné pravidlo pro zkušební období, měsíční platbu i měsíc
 * minut. Počítá v pásmu, ve kterém je začátek (firma ho zakládá ve svém); 31. ledna skončí
 * posledního února.
 */
final class CalendarMonth
{
    /** Konec měsíce, který začíná v `$start`. */
    public static function after(CarbonImmutable $start): CarbonImmutable
    {
        return $start->addMonthNoOverflow();
    }
}
