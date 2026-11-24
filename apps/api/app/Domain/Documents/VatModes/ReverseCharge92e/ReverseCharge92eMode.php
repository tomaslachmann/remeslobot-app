<?php

namespace App\Domain\Documents\VatModes\ReverseCharge92e;

use App\Domain\Documents\VatModes\UntaxedMode;

/** Přenesená daňová povinnost u stavebních prací: daň přiznává odběratel (§ 92e ZDPH). */
final class ReverseCharge92eMode extends UntaxedMode
{
    public function name(): string
    {
        return 'reverse_charge_92e';
    }

    /** `daň odvede zákazník` požaduje na daňovém dokladu § 29 odst. 2 písm. c ZDPH. */
    public function notice(): string
    {
        return 'Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).';
    }

    public function customerOwesVat(): bool
    {
        return true;
    }

    /**
     * Rozhodnutí manažera z review #496: cena s DPH by se tu potichu spočítala jako základ.
     *
     * TODO(#487): platí do odpovědi účetní, jak s cenou s DPH v tomto režimu zacházet.
     */
    public function allowsGrossPrices(): bool
    {
        return false;
    }

    /** „4“: poskytnutí stavebních nebo montážních prací (§ 92e ZDPH). */
    public function reverseChargeCode(): string
    {
        return '4';
    }

    /**
     * Popis řádku rekapitulace. Sloupce sazby a DPH zůstávají prázdné a pod tabulkou je {@see notice()}
     * (zakladatel 24. 11. 2026, #1449); sazbu u § 92e řeší účetní v #487.
     */
    public function printedLabel(): string
    {
        return 'přenesená daňová povinnost';
    }
}
