<?php

namespace App\Domain\Documents\PriceBases;

use App\Domain\Documents\PriceBases\Gross\GrossBasis;
use App\Domain\Documents\PriceBases\Net\NetBasis;
use App\Support\Registry\NamedRegistry;

/**
 * Registr základů ceny. Výpočet je čistá funkce bez kontejneru, proto se moduly registrují tady
 * a ne tagem v service provideru, stejně jako režimy DPH.
 * Zápis `price_basis` kontroluje tento registr (nabídka, vystavení dokladu), CHECK sloupce jen tvar jména.
 *
 * @extends NamedRegistry<PriceBasis>
 */
final class PriceBases extends NamedRegistry
{
    public static function registered(): self
    {
        return new self([new NetBasis, new GrossBasis]);
    }

    protected function kind(): string
    {
        return 'Základ ceny';
    }

    protected function type(): string
    {
        return PriceBasis::class;
    }
}
