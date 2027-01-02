<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\PriceBases\PriceBasis;
use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Jediný výpočet součtů nabídky a dokladu (ADR 0039, CONTEXT: Rekapitulace DPH): čistá funkce
 * bez databáze a kontejneru, částky jen celočíselně v haléřích. Položka se zaokrouhlí sama,
 * DPH se počítá ze součtu položek v každé skupině rekapitulace, ne po položkách. Podle druhu
 * se nevětví: sazbu a text dává modul {@see VatMode}, vzorec modul {@see PriceBasis}.
 *
 * Sazba se vybírá podle data plnění; datum vystavení vstupem vůbec není.
 *
 * Částky položky (základ, DPH, celkem a jednotková cena bez DPH i s DPH, #270) potřebují doklad podle § 29
 * ZDPH, PDF i ISDOC. Rekapitulace jimi zůstává beze změny: DPH skupiny se rozdělí na její položky tak,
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
     * @param  array<int, LineItem>  $lines  položky v pořadí pole; klíče se nepoužijí
     * @param  string  $priceBasis  jméno modulu z {@see PriceBases}
     * @param  LocalDate  $taxableDate  den plnění, podle kterého se vybírá sazba. U dobropisu je to
     *                                  den původního plnění, ne `taxable_date` dobropisu
     *                                  (`CreditNoteContent`, #54).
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
        // Pořadí položek je pořadí výstupu; pole s jinými klíči by po seřazení prohodilo položky proti sazbám.
        $lines = array_values($lines);
        $basis = PriceBases::registered()->get($priceBasis);
        $modes = VatModes::registered();
        $groups = [];
        $notices = [];

        foreach ($lines as $index => $line) {
            $mode = $modes->get($line->vatMode);
            $basis->assertAllows($mode);
            $rateBp = $mode->rateBp($line->vatCode, $taxableDate, $rates);

            $key = self::group($mode->name(), $line->vatCode, $rateBp);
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
     * Součty opravy (dobropisu, #54) jako rozdíl dokladu po opravě a před ní: `$before` jsou položky faktury
     * s dřívějšími opravami, `$corrections` nové opravy (záporné). Rekapitulace, DPH i částka k úhradě jsou rozdíl
     * výpočtu {@see compute()} nad `$before` s opravami a nad `$before`, takže opravy po částech dají dohromady přesně
     * celou fakturu i se zaokrouhlením DPH a hotovosti a oprava celé faktury najednou je její přesné zrcadlo. DPH
     * rozdílu skupiny se na položky opravy rozdělí stejně jako u dokladu ({@see splitVat()}).
     *
     * Dobropis řečené částky s DPH u cen bez DPH potřebuje někdy DPH o haléř jinou, než dá vzorec (#2563): `$driftBefore`
     * a `$driftAfter` říkají, o kolik se DPH dokladu před opravami a po nich od vzorce liší, podle {@see self::group()}.
     *
     * TODO(#487): metodu rozdílu (§ 45 odst. 1 písm. f a g ZDPH) potvrdí účetní.
     *
     * @param  array<int, LineItem>  $before  položky před opravou; klíče se nepoužijí
     * @param  array<int, LineItem>  $corrections  položky opravy v pořadí dobropisu; klíče se nepoužijí
     * @param  array<string, int>  $driftBefore
     * @param  array<string, int>  $driftAfter
     *
     * @throws Rejection jako {@see compute()}
     */
    public static function correction(array $before, array $corrections, string $priceBasis, LocalDate $taxableDate, PaymentMethod $paymentMethod, VatRateSchedule $rates, array $driftBefore = [], array $driftAfter = []): ComputedTotals
    {
        $corrections = array_values($corrections);
        $previous = self::compute($before, $priceBasis, $taxableDate, $paymentMethod, $rates);
        $after = self::compute([...array_values($before), ...$corrections], $priceBasis, $taxableDate, $paymentMethod, $rates);
        $basis = PriceBases::registered()->get($priceBasis);
        $modes = VatModes::registered();
        $groups = [];
        $notices = [];

        foreach ($corrections as $index => $line) {
            $mode = $modes->get($line->vatMode);
            $rateBp = $mode->rateBp($line->vatCode, $taxableDate, $rates);
            $key = self::group($mode->name(), $line->vatCode, $rateBp);
            $groups[$key] ??= ['mode' => $mode->name(), 'code' => $line->vatCode, 'rate_bp' => $rateBp, 'amounts' => []];
            $groups[$key]['amounts'][$index] = $line->amount();
            $notices[] = $mode->notice();
        }

        $recap = [];
        $computedLines = [];
        foreach ($groups as $group) {
            $zero = RecapRow::of($group['mode'], $group['code'], $group['rate_bp'], 0, $basis);
            $row = self::row($after, $group['mode'], $group['code'], $group['rate_bp']) ?? $zero;
            $row = $row->less(self::row($previous, $group['mode'], $group['code'], $group['rate_bp']) ?? $zero);
            $key = self::group($group['mode'], $group['code'], $group['rate_bp']);
            $row = $row->withVatShifted(ExactAmount::subtract($driftAfter[$key] ?? 0, $driftBefore[$key] ?? 0));
            $recap[] = $row;
            foreach (self::splitVat($group['amounts'], $group['rate_bp'], $row->vat, $basis) as $index => $vat) {
                $computedLines[$index] = self::line($corrections[$index], $group['amounts'][$index], $group['rate_bp'], $vat, $basis);
            }
        }
        ksort($computedLines);
        $total = ExactAmount::sum(array_map(fn (RecapRow $row) => $row->total, $recap));
        $payableOf = fn (ComputedTotals $totals, int $drift): int => ExactAmount::roundToMultiple(ExactAmount::sum([$totals->total, $drift]), $paymentMethod->roundingUnit());
        $payable = ExactAmount::subtract($payableOf($after, ExactAmount::sum(array_values($driftAfter))), $payableOf($previous, ExactAmount::sum(array_values($driftBefore))));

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

    /** Klíč skupiny rekapitulace: režim, kód a sazba DPH. */
    public static function group(string $mode, ?string $code, int $rateBp): string
    {
        return "{$mode}|{$code}|{$rateBp}";
    }

    /** Řádek rekapitulace skupiny režimu, kódu a sazby; `null`, když ji doklad nemá. */
    private static function row(ComputedTotals $totals, string $mode, ?string $code, int $rateBp): ?RecapRow
    {
        foreach ($totals->recap as $row) {
            if ($row->vatMode === $mode && $row->vatCode === $code && $row->vatRateBp === $rateBp) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Rozdělení DPH skupiny rekapitulace na její položky. Každá položka dostane DPH ze své částky týmž vzorcem
     * jako skupina (`PriceBasis::vat()`). Rozdíl proti DPH rekapitulace vzniká jen zaokrouhlením po položkách;
     * po haléři ho nesou nejdřív řádky s opačným znaménkem, než má součet skupiny (na nabídce a faktuře řádky slev,
     * na dobropisu faktury se slevou kladný řádek slevy; #2563), takže položka ukáže DPH ze své částky, a mezi řádky
     * téhož znaménka ty s největší částkou v absolutní hodnotě, při shodě ten dřív v pořadí. Haléř dostane
     * jen položka, které nezmění znaménko DPH proti její částce: položka se stejným znaménkem jako rozdíl, nebo
     * s nenulovou DPH, kterou haléř posune k nule. Nulová položka DPH nedostane. Součet je přesně `$vat`, výsledek
     * je deterministický a dobropis je zrcadlem faktury po řádcích, i když faktura nese slevu.
     *
     * TODO(#487): způsob rozdělení haléřů zkontroluje účetní spolu se zaokrouhlením.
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
        $step = $difference > 0 ? 1 : -1;
        $order = array_keys(array_filter($amounts, fn (int $amount, int $index) => ($amount !== 0 && ($amount <=> 0) === $step) || $shares[$index] !== 0, ARRAY_FILTER_USE_BOTH));
        $sign = ExactAmount::sum(array_values($amounts)) <=> 0;
        $against = fn (int $index): int => $sign !== 0 && ($amounts[$index] <=> 0) === -$sign ? 0 : 1;
        usort($order, fn (int $a, int $b) => $against($a) <=> $against($b) ?: bccomp(ltrim((string) $amounts[$b], '-'), ltrim((string) $amounts[$a], '-'), 0) ?: $a <=> $b);
        // U zbytků po pár haléřích nemusí haléř podle pravidla nést nikdo: ponese ho nenulová položka.
        $order = $order === [] ? array_keys(array_filter($amounts)) : $order;
        // Zaokrouhlení po položkách dá rozdíl nejvýš počtu položek a dva haléře navíc přinese dobropis řečené částky.
        if ($order === [] || abs($difference) > count($order) + 2) {
            throw new LogicException("Rozdíl {$difference} hal. DPH skupiny se na její položky nevejde.");
        }

        for ($carried = 0; $carried < abs($difference); $carried++) {
            $index = $order[$carried % count($order)];
            $shares[$index] = ExactAmount::sum([$shares[$index], $step]);
        }

        return $shares;
    }

    /**
     * Částky jedné položky: základ, DPH a celkem z rozdělení DPH skupiny a jednotková cena na obou stranách základu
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
