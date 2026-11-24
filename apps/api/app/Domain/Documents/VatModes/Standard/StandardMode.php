<?php

namespace App\Domain\Documents\VatModes\Standard;

use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/** Plátce účtuje DPH sazbou platnou k datu plnění. */
final class StandardMode implements VatMode
{
    public function name(): string
    {
        return 'standard';
    }

    public function rateBp(?string $vatCode, LocalDate $taxableDate, VatRateSchedule $rates): int
    {
        return $rates->rateBp(
            $vatCode ?? throw new InvalidArgumentException('Položka v režimu standard potřebuje kód sazby.'),
            $taxableDate,
        );
    }

    public function notice(): ?string
    {
        return null;
    }

    /** Daň účtuje řemeslník a je v částce dokladu. */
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

    /** Sazba v basis pointech jako procenta: 2100 je „21 %“, 1250 „12,5 %“ (celými čísly, ADR 0039). */
    public function printedRate(int $rateBp): string
    {
        $fraction = rtrim(sprintf('%02d', $rateBp % 100), '0');

        return intdiv($rateBp, 100).($fraction === '' ? '' : ','.$fraction).' %';
    }

    public function printedLabel(): ?string
    {
        return null;
    }
}
