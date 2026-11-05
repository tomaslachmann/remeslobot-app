<?php

namespace App\Domain\Documents\VatModes\Exempt;

use App\Domain\Documents\VatModes\UntaxedMode;

/**
 * Plnění osvobozené od daně.
 *
 * TODO(#48): doklad musí odkázat na konkrétní ustanovení zákona. To záleží na plnění, ne na
 * režimu, takže text sem nepatří a doplní ho vystavení dokladu.
 */
final class ExemptMode extends UntaxedMode
{
    public function name(): string
    {
        return 'exempt';
    }
}
