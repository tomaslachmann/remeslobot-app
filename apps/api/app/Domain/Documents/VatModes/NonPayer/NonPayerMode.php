<?php

namespace App\Domain\Documents\VatModes\NonPayer;

use App\Domain\Documents\VatModes\UntaxedMode;

/** Řemeslník není plátce DPH. */
final class NonPayerMode extends UntaxedMode
{
    public function name(): string
    {
        return 'non_payer';
    }

    /** Tisk dokladu neplátce DPH vůbec neuvádí (ani rekapitulaci), popis režimu proto nemá. */
    public function printedLabel(): ?string
    {
        return null;
    }
}
