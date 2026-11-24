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

    /** Bez daně úplně: neplátce ji neúčtuje a osvobozené plnění ji nemá, odběratel nic neodvádí. */
    public function customerOwesVat(): bool
    {
        return false;
    }

    public function allowsGrossPrices(): bool
    {
        return true;
    }

    public function reverseChargeCode(): ?string
    {
        return null;
    }

    /** Daň ani sazbu doklad u režimu bez daně neuvádí; popis režimu dává {@see printedLabel()}. */
    final public function printedRate(int $rateBp): ?string
    {
        return null;
    }
}
