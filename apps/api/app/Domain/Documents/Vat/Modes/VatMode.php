<?php

namespace App\Domain\Documents\Vat\Modes;

use App\Domain\Documents\Vat\Rates\VatRateSchedule;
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
     * @throws InvalidArgumentException když kód sazby k režimu nepatří nebo sazba pro datum není
     */
    public function rateBp(?string $vatCode, LocalDate $taxableDate, VatRateSchedule $rates): int;

    /** Text, který musí být na dokladu s touto položkou. */
    public function notice(): ?string;
}
