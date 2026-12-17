<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Actions\Rejection;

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

    /**
     * Obecná mez zaokrouhlení k úhradě pro každý doklad: násobek jednotky, který se od součtu liší méně než
     * o jednotku. Faktura má zaokrouhlení nejvýš polovinu jednotky, dobropis jako rozdíl dvou zaokrouhlení
     * (`DocumentTotals::correction()`) skoro celou; přesné pravidlo typu dokladu je `DocumentType::payableFits()`.
     *
     * Mez platí pro nezápornou fakturu před opravou i po ní; zápornou položku faktura nemá, ani sleva z nabídky ne
     * (snižuje ceny položek, #1537).
     *
     * @throws Rejection když je rozdíl mimo rozsah částky ({@see ExactAmount})
     */
    public function fitsRounding(int $total, int $payable): bool
    {
        $unit = $this->roundingUnit();

        return $payable % $unit === 0 && abs(ExactAmount::subtract($payable, $total)) < $unit;
    }

    /**
     * Platí se převodem na účet: doklad pak nese QR platbu, číslo účtu a variabilní symbol. Hotovost nic z toho,
     * ani když má snímek výchozí účet firmy; tiskne se jen „hotově“ (zakladatel 22. 11. 2026 v #271 a 24. 11. 2026
     * v #1449). Jedno pravidlo pro QR i tisk, aby se nerozešly.
     */
    public function paysToAccount(): bool
    {
        return match ($this) {
            self::Cash => false,
            self::Cashless => true,
        };
    }

    /** Způsob úhrady na tištěném dokladu (#1449, design sekce 19: „Způsob úhrady převodem“). */
    public function printedName(): string
    {
        return match ($this) {
            self::Cash => 'hotově',
            self::Cashless => 'převodem',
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
