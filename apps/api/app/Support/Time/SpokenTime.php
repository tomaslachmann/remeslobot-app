<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use IntlDateFormatter;

/**
 * Okamžik česky pro text člověku, v pásmu firmy („úterý 10. 11. v 10:00“, ICU): jediné místo
 * toho formátu pro šablony zpráv i zprávy řemeslníkovi.
 */
final class SpokenTime
{
    public static function of(CarbonImmutable $at, Timezone $timezone): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $timezone->name, null, "EEEE d. M. 'v' H:mm");

        return (string) $formatter->format($at->toDateTimeImmutable());
    }
}
