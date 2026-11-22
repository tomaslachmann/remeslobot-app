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
 * Částky položky (základ, DPH, celkem a jednotková cena bez DPH i s DPH, #270) potřebují doklad podle § 29
 * ZDPH, PDF i ISDOC. Rekapitulace jimi zůstává beze změny: DPH skupiny se rozpočítá na její položky tak,
 * aby součet dal přesně DPH rekapitulace ({@see splitVat()}).
 *
 * TODO(#487): golden fixtures (`tests/Fixtures/DocumentTotals`) zkontroluje účetní. Do té doby
 * nesmí z tohoto výpočtu vzniknout skutečný doklad.
 *
 * @phpstan-import-type ComputedLine from ComputedTotals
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
        $groups = [];
        $notices = [];

        foreach ($lines as $index => $line) {
            $mode = $modes->get($line->vatMode);
            $basis->assertAllows($mode);
            $rateBp = $mode->rateBp($line->vatCode, $taxableDate, $rates);

            $key = "{$mode->name()}|{$line->vatCode}|{$rateBp}";
            $groups[$key] ??= ['mode' => $mode->name(), 'code' => $line->vatCode, 'rate_bp' => $rateBp, 'amounts' => []];
            $groups[$key]['amounts'][$index] = $line->amount();
            $notices[] = $mode->notice();
        }

        $recap = [];
        $computedLines = [];
        foreach ($groups as $group) {
            $row = RecapRow::of($group['mode'], $group['code'], $group['rate_bp'], ExactAmount::sum(array_values($group['amounts'])), $basis);
            $recap[] = $row;
            foreach (self::splitVat($group['amounts'], $group['rate_bp'], $row->vat, $basis) as $index => $vat) {
                $computedLines[$index] = self::line($lines[$index], $group['amounts'][$index], $group['rate_bp'], $vat, $basis);
            }
        }
        ksort($computedLines);
        $total = ExactAmount::sum(array_map(fn (RecapRow $row) => $row->total, $recap));
        $payable = ExactAmount::roundToMultiple($total, $paymentMethod->roundingUnit());

        return new ComputedTotals(
            lines: array_values($computedLines),
            recap: $recap,
            base: ExactAmount::sum(array_map(fn (RecapRow $row) => $row->base, $recap)),
            vat: ExactAmount::sum(array_map(fn (RecapRow $row) => $row->vat, $recap)),
            total: $total,
            cashRounding: ExactAmount::subtract($payable, $total),
            payable: $payable,
            notices: array_values(array_unique(array_filter($notices, fn (?string $notice) => $notice !== null))),
        );
    }

    /**
     * DPH skupiny rekapitulace rozpočtené na její položky. Každá položka dostane DPH ze své částky týmž vzorcem
     * jako skupina (`PriceBasis::vat()`). Rozdíl proti DPH rekapitulace vzniká jen zaokrouhlením po položkách
     * a je nejvýš haléř na položku; po haléři ho nesou položky s největší částkou v absolutní hodnotě, při shodě
     * ta dřív v pořadí. Součet je tak přesně `$vat` a dobropis je zrcadlem faktury.
     *
     * TODO(#487): způsob rozpočtu haléřů zkontroluje účetní spolu se zaokrouhlením.
     *
     * @param  array<int, int>  $amounts  částky položek skupiny podle pořadí na dokladu
     * @return array<int, int> DPH položek se stejnými klíči
     *
     * @throws Rejection když je částka mimo rozsah
     */
    private static function splitVat(array $amounts, int $rateBp, int $vat, PriceBasis $basis): array
    {
        $shares = array_map(fn (int $amount) => $basis->vat($amount, $rateBp), $amounts);
        $difference = ExactAmount::subtract($vat, ExactAmount::sum(array_values($shares)));
        if ($difference === 0) {
            return $shares;
        }
        $order = array_keys($amounts);
        usort($order, fn (int $a, int $b) => bccomp(ltrim((string) $amounts[$b], '-'), ltrim((string) $amounts[$a], '-'), 0) ?: $a <=> $b);
        $step = $difference > 0 ? 1 : -1;

        for ($i = 0; $i < abs($difference); $i++) {
            $index = $order[$i % count($order)];
            $shares[$index] = ExactAmount::sum([$shares[$index], $step]);
        }

        return $shares;
    }

    /**
     * Částky jedné položky: základ, DPH a celkem z rozpočtu skupiny a jednotková cena na obou stranách základu
     * ceny. Jednotková cena se přepočte týmž vzorcem jako skupina, half-up od nuly.
     *
     * TODO(#487): zaokrouhlení jednotkové ceny bez DPH u cen s DPH (§ 29 odst. 1 písm. i ZDPH) zkontroluje účetní.
     *
     * @return ComputedLine
     *
     * @throws Rejection když je částka mimo rozsah
     */
    private static function line(LineItem $line, int $amount, int $rateBp, int $vat, PriceBasis $basis): array
    {
        $base = $basis->base($amount, $vat);
        $unitVat = $basis->vat($line->unitPrice, $rateBp);
        $unitNet = $basis->base($line->unitPrice, $unitVat);

        return [
            'amount' => $amount,
            'vat_rate_bp' => $rateBp,
            'base' => $base,
            'vat' => $vat,
            'total' => ExactAmount::sum([$base, $vat]),
            'unit_price_net' => $unitNet,
            'unit_price_gross' => ExactAmount::sum([$unitNet, $unitVat]),
        ];
    }
}
