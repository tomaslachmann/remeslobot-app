<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\PriceList\Check\PreviewedPrice;
use App\Domain\PriceList\Check\PriceListCheck;

/**
 * Náhled částek bloku ({@see Totals}): součty známých řádků z `DocumentTotals`. Je to jen
 * náhled, závazek vzniká až vystavením dokladu (návrh §3.3). Řádek, jehož částku nejde
 * spočítat, v součtu není a náhled je neúplný (zakladatel 5. 11. 2026: „Neúplný součet
 * (Recommended)“).
 */
final readonly class TotalsPreview
{
    /**
     * @param  list<string>  $rows  `row_id` započtených řádků ve stejném pořadí jako `$totals->lines`
     * @param  list<string>  $unknownRows  `row_id` řádků, jejichž částku náhled nezná
     * @param  'net'|'gross'  $priceBasis  základ ceny firmy: jsou částky řádků bez DPH, nebo s DPH
     * @param  list<array{origin: string, amount: int, relation: string, list_unit_price?: int}>  $prices  cena každého započteného řádku ve stejném pořadí jako `$rows` ({@see PricedLine::price()})
     * @param  list<PricedLine>  $pricedLines  každý započtený řádek ve stejném pořadí jako `$rows`: s čím náhled počítal a z čeho řádek vznikl. Převezme to vystavení dokladu (#48), aby řemeslník schválil, co viděl
     * @param  array<string, PreviewedPrice>  $listPrices  podle `row_id`: položka ceníku a cena za jednotku u řádků bez řečené ceny, počítaných cenou ceníku. Původ ceny pro akci, která blok přijme ({@see PriceListCheck}, #99); řádek s řečenou cenou na ceníku nezávisí a tady není, ani když se ceníku rovnala (#1162)
     */
    public function __construct(public array $rows, public array $unknownRows, public string $priceBasis, public array $prices, public ComputedTotals $totals, public array $listPrices = [], public array $pricedLines = []) {}

    public function complete(): bool
    {
        return $this->unknownRows === [];
    }

    /**
     * Tvar součtů dokladu (`ComputedTotals::toArray()`) s `row_id` u každého řádku, označený
     * jako náhled, s úplností, řádky, které v součtu chybí, a základem ceny řádků. Každý řádek nese
     * cenu, se kterou se počítal (`price`): cenu ceníku (`price_list`), nebo řečenou (`said`) s cenou ceníku za
     * jednotku (`list_unit_price`), když ji položka z ceníku má jinou.
     *
     * @return array{preview: true, complete: bool, unknown_rows: list<string>, price_basis: 'net'|'gross', lines: list<array{row_id: string, amount: int, vat_rate_bp: int, price: array{origin: string, amount: int, relation: string, list_unit_price?: int}}>, recap: list<array{vat_mode: string, vat_code: string|null, vat_rate_bp: int, base: int, vat: int, total: int}>, base: int, vat: int, total: int, cash_rounding: int, payable: int, notices: list<string>}
     */
    public function toArray(): array
    {
        return [
            'preview' => true,
            'complete' => $this->complete(),
            'unknown_rows' => $this->unknownRows,
            'price_basis' => $this->priceBasis,
            ...$this->totals->toArray(),
            // Řádek náhledu nese jen částku a sazbu; částky položky z rozdělení DPH (#270) jsou pro vystavený doklad.
            'lines' => array_map(fn (string $rowId, array $line, array $price) => ['row_id' => $rowId, 'amount' => $line['amount'], 'vat_rate_bp' => $line['vat_rate_bp'], 'price' => $price], $this->rows, $this->totals->lines, $this->prices),
        ];
    }
}
