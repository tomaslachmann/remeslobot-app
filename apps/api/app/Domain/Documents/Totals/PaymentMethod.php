<?php

namespace App\Domain\Documents\Totals;

/**
 * Jak se doklad platí; rozhoduje jen o zaokrouhlení hotovosti (CONTEXT: Zaokrouhlení hotovosti).
 * Jedno pravidlo s jedním parametrem, proto výčet, ne modul v registru.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Cashless = 'cashless';

    /** Násobek v haléřích, na který se zaokrouhlí částka k úhradě: hotovost na celé koruny. */
    public function roundingUnit(): int
    {
        return match ($this) {
            self::Cash => 100,
            self::Cashless => 1,
        };
    }
}
