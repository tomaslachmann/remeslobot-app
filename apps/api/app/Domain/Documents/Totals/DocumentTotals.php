<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;

/**
 * Jediný výpočet součtů nabídky a dokladu (ADR 0039, CONTEXT: Rekapitulace DPH): čistá funkce
 * bez databáze a kontejneru, částky jen celočíselně v haléřích. Položka se zaokrouhlí sama,
 * DPH se počítá ze součtu položek v každé skupině rekapitulace, ne po položkách. Podle druhu
 * se nevětví: sazbu a text dává modul {@see VatMode}, vzorec modul {@see PriceBasis}.
 *
 * Sazba se vybírá podle data plnění; datum vystavení vstupem vůbec není.
 *
 * TODO(#487): golden fixtures (`tests/Fixtures/DocumentTotals`) zkontroluje účetní. Do té doby
 * nesmí z tohoto výpočtu vzniknout skutečný doklad.
 */
final class DocumentTotals
{
    /**
     * @param  list<LineItem>  $lines
     * @param  string  $priceBasis  jméno modulu z {@see PriceBases}
     * @param  LocalDate  $taxableDate  den plnění, podle kterého se vybírá sazba. U dobropisu je to
     *                                  den původního plnění, ne `taxable_date` dobropisu.
     *                                  TODO(#54): dobropis sem předá den plnění původní faktury.
     *
     * @throws Rejection když sazba pro den neplatí, režim nedovoluje základ ceny nebo je částka mimo rozsah
     */
    public static function compute(
        array $lines,
        string $priceBasis,
        LocalDate $taxableDate,
        PaymentMethod $paymentMethod,
        VatRateSchedule $rates,
    ): ComputedTotals {
        $basis = PriceBases::registered()->get($priceBasis);
        $modes = VatModes::registered();
        $computedLines = [];
        $groups = [];
        $notices = [];

        foreach ($lines as $line) {
            $mode = $modes->get($line->vatMode);
            $basis->assertAllows($mode);
            $rateBp = $mode->rateBp($line->vatCode, $taxableDate, $rates);
            $amount = $line->amount();
            $computedLines[] = ['amount' => $amount, 'vat_rate_bp' => $rateBp];

            $key = "{$mode->name()}|{$line->vatCode}|{$rateBp}";
            $groups[$key] ??= ['mode' => $mode->name(), 'code' => $line->vatCode, 'rate_bp' => $rateBp, 'amounts' => []];
            $groups[$key]['amounts'][] = $amount;
            $notices[] = $mode->notice();
        }

        $recap = array_map(
            fn (array $group) => RecapRow::of($group['mode'], $group['code'], $group['rate_bp'], ExactAmount::sum($group['amounts']), $basis),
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
