<?php

namespace App\Domain\Exports\MonthlyPack;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Rules\Activities\OptionalActivity;

/**
 * Činnost „podklady pro účetní každý měsíc“ (#2538): sama od sebe je skládá a nabízí nebo posílá `ScheduledMonthlyPack`.
 * Vypnout ji chce třeba ten, kdo je v paušální dani.
 */
final readonly class MonthlyPackActivity implements OptionalActivity
{
    public const string NAME = 'accountant_pack';

    public function name(): string
    {
        return self::NAME;
    }

    public function action(): string
    {
        return SharePack::class;
    }

    /** Znění vybral zakladatel 30. 12. 2026: „Chystej / nechystej (Recommended)“. */
    public function sentence(bool $enabled): string
    {
        return $enabled ? 'Podklady pro účetní chystej každý měsíc.' : 'Podklady pro účetní nechystej.';
    }

    /** Znění zakladatel 31. 12. 2026; {@see self::endedOff()} 30. 12. 2026. */
    public function staysOff(bool $agreed): string
    {
        return 'Podklady pro účetní ale dál chystat nebudu.'.($agreed ? ' Máme domluveno, že je nepřipravuju.' : '');
    }

    public function endedOff(TradesmanAddress $address): string
    {
        return $address->pick('Dohodu zruším. Podklady začnu automaticky chystat, až mi řekneš.', 'Dohodu zruším. Podklady začnu automaticky chystat, až mi řeknete.');
    }
}
