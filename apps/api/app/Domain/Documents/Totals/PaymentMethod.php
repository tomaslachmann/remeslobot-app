<?php

namespace App\Domain\Documents\Totals;

/**
 * Jak se doklad platí (CONTEXT: Způsob platby); rozhoduje o zaokrouhlení hotovosti a o QR platbě (hotovost ji
 * nedostane, #271). Zapečetí se do vystaveného dokladu. Každé pravidlo je jedna hodnota podle způsobu platby,
 * proto výčet, ne modul v registru.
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

    /** Jestli doklad dostane QR platbu: hotovost ne (rozhodnutí zakladatele 22. 11. 2026, #271). */
    public function hasPaymentQr(): bool
    {
        return match ($this) {
            self::Cash => false,
            self::Cashless => true,
        };
    }

    /** Kód způsobu úhrady `PaymentMeansCode` v ISDOC 6.0.2: 10 v hotovosti, 42 převodem na účet. */
    public function isdocCode(): int
    {
        return match ($this) {
            self::Cash => 10,
            self::Cashless => 42,
        };
    }
}
