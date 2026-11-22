<?php

namespace App\Domain\Documents\Totals;

/**
 * Výsledek {@see DocumentTotals}: všechny částky jsou celé haléře. `$cashRounding` je samostatný
 * řádek mimo základ a DPH, `$payable` = `$total` + `$cashRounding`. `$lines` jsou ve stejném
 * pořadí jako vstup a nesou snapshot sazby položky a částky položky: `amount` je součin množství
 * a ceny tak, jak ji zadává základ ceny, `base` + `vat` = `total` je rozdělení rekapitulace na položky (součet
 * `vat` položek skupiny je přesně `vat` jejího řádku rekapitulace) a `unit_price_net`
 * a `unit_price_gross` jsou jednotková cena bez DPH a s DPH, kterou daňový doklad uvádí
 * (§ 29 odst. 1 písm. i ZDPH).
 *
 * @phpstan-type ComputedLine array{amount: int, vat_rate_bp: int, base: int, vat: int, total: int, unit_price_net: int, unit_price_gross: int}
 */
final readonly class ComputedTotals
{
    /**
     * @param  list<ComputedLine>  $lines
     * @param  list<RecapRow>  $recap
     * @param  list<string>  $notices  povinné texty na doklad z režimů DPH
     */
    public function __construct(
        public array $lines,
        public array $recap,
        public int $base,
        public int $vat,
        public int $total,
        public int $cashRounding,
        public int $payable,
        public array $notices,
    ) {}

    /**
     * Tvar golden fixtures a snapshotu v `totals jsonb`.
     *
     * @return array{lines: list<ComputedLine>, recap: list<array{vat_mode: string, vat_code: string|null, vat_rate_bp: int, base: int, vat: int, total: int}>, base: int, vat: int, total: int, cash_rounding: int, payable: int, notices: list<string>}
     */
    public function toArray(): array
    {
        return [
            'lines' => $this->lines,
            'recap' => array_map(fn (RecapRow $row) => $row->toArray(), $this->recap),
            'base' => $this->base,
            'vat' => $this->vat,
            'total' => $this->total,
            'cash_rounding' => $this->cashRounding,
            'payable' => $this->payable,
            'notices' => $this->notices,
        ];
    }
}
