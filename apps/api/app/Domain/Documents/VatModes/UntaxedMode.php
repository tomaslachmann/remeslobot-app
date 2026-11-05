<?php

namespace App\Domain\Documents\VatModes;

use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/** Společný základ režimů, ve kterých řemeslník DPH neúčtuje: sazbu nemají. */
abstract class UntaxedMode implements VatMode
{
    final public function rateBp(?string $vatCode, LocalDate $taxableDate, VatRateSchedule $rates): int
    {
        if ($vatCode !== null) {
            throw new InvalidArgumentException("Položka v režimu {$this->name()} nemá sazbu, přišel kód {$vatCode}.");
        }

        return 0;
    }

    public function notice(): ?string
    {
        return null;
    }

    public function allowsGrossPrices(): bool
    {
        return true;
    }
}
