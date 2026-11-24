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
     * TODO(#47): mez platí jen pro nezápornou fakturu před opravou i po ní. Až faktura ponese slevu jako zápornou
     * položku (volby slevy z #64 nad verzí nabídky), mohou mít obě zaokrouhlení opačné znaménko a rozdíl je přesně
     * jednotka: hotově +200,00 a −99,50 Kč (k úhradě 101 Kč), dobropis celé první položky má k úhradě −201 Kč při
     * součtu −200 Kč. Pak mez u dobropisu musí být `<=` nebo strop na celou fakturu.
     *
     * @throws Rejection když je rozdíl mimo rozsah částky ({@see ExactAmount})
     */
    public function fitsRounding(int $total, int $payable): bool
    {
        $unit = $this->roundingUnit();

        return $payable % $unit === 0 && abs(ExactAmount::subtract($payable, $total)) < $unit;
    }

    /** Jestli doklad dostane QR platbu: hotovost ne (rozhodnutí zakladatele 22. 11. 2026, #271). */
    public function hasPaymentQr(): bool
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

    /**
     * Jestli tištěný doklad uvede číslo účtu a variabilní symbol: hotovost ne, i když má ve snímku výchozí účet
     * firmy; tiskne se jen „hotově“ (zakladatel 24. 11. 2026, #1449).
     */
    public function printsBankDetails(): bool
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
