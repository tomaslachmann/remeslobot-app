<?php

namespace App\Domain\Documents\VatModes;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Registry\Named;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Režim DPH položky (CONTEXT: Režim DPH; ADR 0039): modul v registru {@see VatModes}.
 * Určuje, jakou sazbou se z položky počítá daň a jaký text režim vyžaduje na dokladu.
 */
interface VatMode extends Named
{
    /**
     * Sazba v basis pointech (2100 = 21 %), kterou se z položky počítá daň. Režim bez DPH vrací 0.
     *
     * @throws InvalidArgumentException když kód sazby k režimu nepatří (chyba volajícího)
     * @throws Rejection když sazba pro datum neplatí
     */
    public function rateBp(?string $vatCode, LocalDate $taxableDate, VatRateSchedule $rates): int;

    /** Text, který musí být na dokladu s touto položkou. */
    public function notice(): ?string;

    /**
     * Je daň z položky mimo částku dokladu a odvede ji odběratel? Pak částka člověku zazní „bez DPH“,
     * i když řemeslník žádnou daň neúčtuje. Obdoba `PriceBasis::excludesVat()` pro režim položky.
     */
    public function customerOwesVat(): bool;

    /** Smí se položka v tomto režimu zadat cenou s DPH (výpočet shora). */
    public function allowsGrossPrices(): bool;

    /**
     * Kód předmětu plnění v tuzemském přenesení daňové povinnosti (číselník `LocalReverseChargeCode`
     * ISDOC 6.0.2, týž jako v kontrolním hlášení), `null` u režimu bez přenesení.
     */
    public function reverseChargeCode(): ?string;

    /**
     * Sazba na tištěném dokladu (#1449), např. „21 %“. `null`: režim daň na dokladu neuvádí, takže se netiskne
     * ani sazba, ani daň (§ 92e, osvobozené plnění, neplátce; „0 %“ by byla sazba, kterou zákon nezná).
     */
    public function printedRate(int $rateBp): ?string;

    /**
     * Popis řádku rekapitulace tištěného dokladu; rozliší řádky režimů bez daně, které by jinak vypadaly stejně.
     * `null` u režimu, kterému stačí sazba.
     */
    public function printedLabel(): ?string;
}
