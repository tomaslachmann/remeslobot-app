<?php

namespace App\Domain\Documents\VatModes;

use App\Domain\Documents\VatModes\Exempt\ExemptMode;
use App\Domain\Documents\VatModes\NonPayer\NonPayerMode;
use App\Domain\Documents\VatModes\ReverseCharge92e\ReverseCharge92eMode;
use App\Domain\Documents\VatModes\Standard\StandardMode;
use App\Support\Registry\NamedRegistry;

/**
 * Registr režimů DPH. Výpočet je čistá funkce bez kontejneru, proto se režimy registrují tady
 * a ne tagem v service provideru: nový režim = nový modul a řádek v {@see registered()}.
 *
 * @extends NamedRegistry<VatMode>
 */
final class VatModes extends NamedRegistry
{
    /**
     * Tvar jména režimu: `reverse_charge_92e` předepisuje ADR 0039 a číslice jsou v něm kvůli
     * paragrafu.
     *
     * TODO(#48): CHECK sloupce `vat_mode` vznikne z této konstanty, ne z `Named::PATTERN`.
     */
    public const string NAME_PATTERN = '^[a-z][a-z0-9_]{0,31}$';

    public static function registered(): self
    {
        return new self([new StandardMode, new ReverseCharge92eMode, new ExemptMode, new NonPayerMode]);
    }

    protected function namePattern(): string
    {
        return self::NAME_PATTERN;
    }

    protected function kind(): string
    {
        return 'Režim DPH';
    }

    protected function type(): string
    {
        return VatMode::class;
    }
}
