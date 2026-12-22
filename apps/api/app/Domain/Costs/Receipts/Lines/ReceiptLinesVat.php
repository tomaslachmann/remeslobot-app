<?php

namespace App\Domain\Costs\Receipts\Lines;

use App\Domain\Costs\Cost;

/**
 * Jsou nákupní ceny položek účtenky s DPH, nebo bez (review #2162, otázka 3)? Čtení položek bere ceny, jak jsou na
 * dokladu, a DPH u položek nečte; poznat to jde jen z čísel: součet položek sedí na zaplacenou částku nákladu (ta je
 * s DPH), nebo na částku bez DPH z účtenky. Když DPH na účtence čitelná není, některá položka nemá cenu celkem, nebo
 * nesedí ani jedno (či obojí), poznat to nejde a Bára to tak dostane. Sazbu položek účtenka v zápisu nenese.
 *
 * @phpstan-import-type StoredLine from ReceiptLines
 */
final class ReceiptLinesVat
{
    /** Ceny položek jsou s DPH. TODO(#746): text pro model bez evalu. */
    public const string WITH_VAT = 'včetně DPH';

    /** Ceny položek jsou bez DPH. TODO(#746): text pro model bez evalu. */
    public const string WITHOUT_VAT = 'bez DPH';

    /** Z účtenky to poznat nejde. TODO(#746): text pro model bez evalu. */
    public const string UNKNOWN = 'z účtenky nejde poznat, jestli s DPH, nebo bez';

    /** Odchylka součtu od částky z haléřového zaokrouhlení (v nejmenší jednotce měny). */
    private const int ROUNDING = 100;

    /** @param list<StoredLine> $lines */
    public static function of(Cost $cost, array $lines): string
    {
        $totals = array_column($lines, 'total');
        if ($cost->total === null || $cost->vat_amount === null || $cost->vat_amount <= 0 || $totals === [] || in_array(null, $totals, true)) {
            return self::UNKNOWN;
        }
        $sum = array_sum($totals);
        $with = abs($sum - $cost->total) <= self::ROUNDING;
        $without = abs($sum - ($cost->total - $cost->vat_amount)) <= self::ROUNDING;

        return match (true) {
            $with && ! $without => self::WITH_VAT,
            $without && ! $with => self::WITHOUT_VAT,
            default => self::UNKNOWN,
        };
    }
}
