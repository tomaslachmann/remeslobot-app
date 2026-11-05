<?php

namespace App\Domain\Documents\Vat\Modes;

use App\Domain\Documents\Vat\Modes\Standard\StandardMode;
use App\Domain\Documents\Vat\Modes\Untaxed\UntaxedMode;
use App\Support\Registry\NamedRegistry;

/**
 * Registr režimů DPH. Výpočet je čistá funkce bez kontejneru, proto se režimy registrují tady
 * a ne tagem v service provideru: nový režim = nový modul a řádek v {@see registered()}.
 *
 * @extends NamedRegistry<VatMode>
 */
final class VatModes extends NamedRegistry
{
    /** Text k § 92e: `daň odvede zákazník` požaduje na daňovém dokladu § 29 ZDPH. */
    private const string REVERSE_CHARGE_NOTICE = 'Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).';

    public static function registered(): self
    {
        return new self([
            new StandardMode,
            new UntaxedMode('reverse_charge_92e', self::REVERSE_CHARGE_NOTICE),
            // TODO(#48): osvobozené plnění musí na dokladu odkázat na konkrétní ustanovení zákona;
            // to záleží na plnění, ne na režimu, takže text sem nepatří a doplní ho vystavení dokladu.
            new UntaxedMode('exempt'),
            new UntaxedMode('non_payer'),
        ]);
    }

    /** Jméno `reverse_charge_92e` předepisuje ADR 0039 a číslice jsou v něm kvůli paragrafu. */
    protected function namePattern(): string
    {
        return '^[a-z][a-z0-9_]{0,31}$';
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
