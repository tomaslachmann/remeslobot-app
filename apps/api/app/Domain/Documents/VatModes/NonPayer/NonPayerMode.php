<?php

namespace App\Domain\Documents\VatModes\NonPayer;

use App\Domain\Documents\Printing\PrintedLines;
use App\Domain\Documents\VatModes\UntaxedMode;

/** Řemeslník není plátce DPH. */
final class NonPayerMode extends UntaxedMode
{
    public function name(): string
    {
        return 'non_payer';
    }

    /** Doklad neplátce DPH nenese vůbec ({@see PrintedLines}), popis režimu nemá. */
    public function printedLabel(): ?string
    {
        return null;
    }
}
