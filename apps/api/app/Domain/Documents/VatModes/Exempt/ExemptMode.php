<?php

namespace App\Domain\Documents\VatModes\Exempt;

use App\Domain\Documents\VatModes\UntaxedMode;

/**
 * Plnění osvobozené od daně.
 *
 * TODO(#487): jaký údaj o osvobození doklad uvede, je otevřená otázka pro účetní: § 29 odst. 2 písm. a ZDPH
 * připouští odkaz na ustanovení i jiný údaj. Do odpovědi režim žádný text nedává.
 */
final class ExemptMode extends UntaxedMode
{
    public function name(): string
    {
        return 'exempt';
    }
}
