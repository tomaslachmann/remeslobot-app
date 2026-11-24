<?php

namespace App\Domain\Documents\Totals;

/**
 * Sazba nebo sleva v basis pointech, jak ji čte člověk: 2100 je „21 %“, 1250 „12,5 %“, 1205 „12,05 %“, 0 „0 %“.
 * Celými čísly (ADR 0039). Text je v ASCII, protože ho čte i model; nezlomitelnou mezeru dává až tisk
 * (`Printing\Typeset`).
 */
final class SpokenPercent
{
    public static function of(int $basisPoints): string
    {
        $hundredths = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return intdiv($basisPoints, 100).($hundredths === '' ? '' : ','.$hundredths).' %';
    }
}
