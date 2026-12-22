<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Http\OpenApi\Names\RegistryNames;

/**
 * Kód sazby DPH z tabulky `vat_rates` ({@see VatRateSchedule::codes()}, #1979): jediný seznam sazeb je ta tabulka,
 * kontrakt ho při exportu jen přečte, takže export potřebuje zmigrovanou databázi (CI i `pnpm contracts` ji mají).
 * V požadavku je výčet jen popis bez `Rule::in`: neznámý kód odmítá doména (`vat_rate_not_found`), ne validace. Mobil jím typuje sazby, které na kartě nabízí.
 */
final class VatCodeName implements RegistryNames
{
    public static function names(): array
    {
        return VatRateSchedule::fromTable()->codes();
    }
}
