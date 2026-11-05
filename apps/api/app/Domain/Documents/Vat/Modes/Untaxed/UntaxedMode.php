<?php

namespace App\Domain\Documents\Vat\Modes\Untaxed;

use App\Domain\Documents\Vat\Modes\VatMode;
use App\Domain\Documents\Vat\Modes\VatModes;
use App\Domain\Documents\Vat\Rates\VatRateSchedule;
use App\Support\Time\LocalDate;
use InvalidArgumentException;

/**
 * Režim, ve kterém řemeslník DPH neúčtuje: liší se jen jménem a textem na dokladu, proto jedna
 * třída s daty. Jednotlivé režimy jsou v {@see VatModes}.
 */
final readonly class UntaxedMode implements VatMode
{
    public function __construct(private string $name, private ?string $notice = null) {}

    public function name(): string
    {
        return $this->name;
    }

    public function rateBp(?string $vatCode, LocalDate $taxableDate, VatRateSchedule $rates): int
    {
        if ($vatCode !== null) {
            throw new InvalidArgumentException("Položka v režimu {$this->name} nemá sazbu, přišel kód {$vatCode}.");
        }

        return 0;
    }

    public function notice(): ?string
    {
        return $this->notice;
    }
}
