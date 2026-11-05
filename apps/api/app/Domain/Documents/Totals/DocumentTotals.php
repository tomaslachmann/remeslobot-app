<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Documents\Vat\Modes\VatMode;
use App\Domain\Documents\Vat\Modes\VatModes;
use App\Domain\Documents\Vat\Rates\VatRateSchedule;
use App\Support\Time\LocalDate;

/**
 * Jediný výpočet součtů nabídky a dokladu (ADR 0039, CONTEXT: Rekapitulace DPH): čistá funkce
 * bez databáze a kontejneru, částky jen celočíselně v haléřích. Položka se zaokrouhlí sama,
 * DPH se počítá ze součtu položek v každé skupině rekapitulace, ne po položkách. Podle druhu
 * se nevětví: sazbu a text dává modul {@see VatMode}, vzorec {@see PriceBasis}.
 *
 * Sazba se vybírá podle data plnění; datum vystavení vstupem vůbec není.
 *
 * TODO(#487): golden fixtures (`tests/Fixtures/DocumentTotals`) zkontroluje účetní. Do té doby
 * nesmí z tohoto výpočtu vzniknout skutečný doklad.
 */
final class DocumentTotals
{
    /**
     * @param  list<TotalsLine>  $lines
     */
    public static function compute(
        array $lines,
        PriceBasis $priceBasis,
        LocalDate $taxableDate,
        PaymentMethod $paymentMethod,
        VatRateSchedule $rates,
    ): ComputedTotals {
        $modes = VatModes::registered();
        $computedLines = [];
        $groups = [];
        $notices = [];

        foreach ($lines as $line) {
            $mode = $modes->get($line->vatMode);
            $rateBp = $mode->rateBp($line->vatCode, $taxableDate, $rates);
            $amount = $line->amount();
            $computedLines[] = ['amount' => $amount, 'vat_rate_bp' => $rateBp];

            $key = "{$mode->name()}|{$line->vatCode}|{$rateBp}";
            $groups[$key] ??= ['mode' => $mode->name(), 'code' => $line->vatCode, 'rate_bp' => $rateBp, 'amounts' => []];
            $groups[$key]['amounts'][] = $amount;
            $notices[] = $mode->notice();
        }

        $recap = array_map(
            fn (array $group) => RecapRow::of($group['mode'], $group['code'], $group['rate_bp'], ExactAmount::sum($group['amounts']), $priceBasis),
            array_values($groups),
        );
        $total = ExactAmount::sum(array_map(fn (RecapRow $row) => $row->total, $recap));
        $payable = ExactAmount::roundToMultiple($total, $paymentMethod->roundingUnit());

        return new ComputedTotals(
            lines: $computedLines,
            recap: $recap,
            base: ExactAmount::sum(array_map(fn (RecapRow $row) => $row->base, $recap)),
            vat: ExactAmount::sum(array_map(fn (RecapRow $row) => $row->vat, $recap)),
            total: $total,
            cashRounding: ExactAmount::subtract($payable, $total),
            payable: $payable,
            notices: array_values(array_unique(array_filter($notices, fn (?string $notice) => $notice !== null))),
        );
    }
}
