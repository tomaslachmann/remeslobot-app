<?php

namespace App\Domain\Documents\Vat\Modes\Standard;

use App\Domain\Documents\Vat\Modes\VatMode;
use App\Domain\Documents\Vat\Rates\VatRateSchedule;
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
}
