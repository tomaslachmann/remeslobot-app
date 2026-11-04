<?php

namespace App\Domain\Actions\Risk;

/**
 * Co třída rizika s akcí udělá (CONTEXT: Třída rizika): provede ji, provede ji a řemeslník dostane
 * zprávu, vznikne z ní návrh, který čeká na řemeslníka, nebo ji odmítne. Hodnota je zároveň
 * jméno modulu rozhodnutí brány nástrojů, který to provede. Případy jdou od nejmírnějšího
 * k nejpřísnějšímu; když typ deklaruje víc tříd, platí nejpřísnější rozhodnutí.
 */
enum Verdict: string
{
    case Execute = 'execute';
    case ExecuteAndNotify = 'execute_and_notify';
    case Propose = 'propose';
    case Reject = 'reject';

    /** Pořadí přísnosti: vyšší je přísnější. */
    public function severity(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    /** Akce se podle verdiktu provede (proveď, proveď a oznam); návrh ani odmítnutí ji neprovedou. */
    public function executes(): bool
    {
        return $this->severity() <= self::ExecuteAndNotify->severity();
    }
}
