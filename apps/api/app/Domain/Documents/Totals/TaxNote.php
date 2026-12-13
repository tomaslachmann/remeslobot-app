<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Documents\VatModes\VatModes;
use App\Support\Json\JsonObjects;

/**
 * Co k částce dokladu říct o dani podle režimů v rekapitulaci součtů (tvar {@see ComputedTotals::toArray()}):
 * daň odvede zákazník ({@see VatMode::customerOwesVat()}) „bez DPH“, daň v částce „s DPH“, žádná daň nic.
 * Na jméno režimu se nikdo neptá. Sdílí ho částka nabídky pro zákazníka, volby slevy pro řemeslníka (#64) i částka
 * dobropisu pro Báru (#54): dobropis má daň zápornou, a i ta je v částce, proto „s DPH“ u každé nenulové daně.
 *
 * TODO(#487): součty, kde je daň zčásti v částce a zčásti ji odvede zákazník, a režim, který registr nezná,
 * větu nemají: ani jedna z obou by nebyla pravdivá, znění určí účetní.
 */
final class TaxNote
{
    /**
     * Přípona k částce („ s DPH“, „ bez DPH“, prázdná); `null` = neznámý režim, smíšená daň nebo součty bez
     * celočíselné daně: chybějící údaj u peněz se neřekne, stejně jako chybějící částka.
     *
     * @param  array<string, mixed>  $totals
     */
    public static function of(array $totals): ?string
    {
        return self::kind($totals)?->value;
    }

    /**
     * Totéž jako {@see self::of()} jako výčet ({@see VatNote}), pro tvrzení šablony zprávy.
     *
     * @param  array<string, mixed>  $totals
     */
    public static function kind(array $totals): ?VatNote
    {
        $vat = $totals['vat'] ?? null;
        $recap = JsonObjects::listed($totals['recap'] ?? null);
        $modes = array_map(fn (array $row): ?VatMode => is_string($row['vat_mode'] ?? null) ? VatModes::registered()->find($row['vat_mode']) : null, $recap);
        if (! is_int($vat) || in_array(null, $modes, true)) {
            return null;
        }
        $owed = count(array_filter($modes, fn (VatMode $mode): bool => $mode->customerOwesVat()));
        if ($owed === 0) {
            // Dobropis má daň zápornou, i ta je v částce.
            return $vat !== 0 ? VatNote::WithVat : VatNote::NoVat;
        }

        return $owed === count($modes) ? VatNote::WithoutVat : null;
    }
}
