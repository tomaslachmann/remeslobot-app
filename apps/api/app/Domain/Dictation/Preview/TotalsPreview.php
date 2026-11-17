<?php

namespace App\Domain\Dictation\Preview;

use App\Domain\Documents\Totals\ComputedTotals;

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
     */
    public function __construct(public array $rows, public array $unknownRows, public ComputedTotals $totals) {}

    public function complete(): bool
    {
        return $this->unknownRows === [];
    }

    /**
     * Tvar součtů dokladu (`ComputedTotals::toArray()`) s `row_id` u každého řádku, označený
     * jako náhled, s úplností a řádky, které v součtu chybí.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'preview' => true,
            'complete' => $this->complete(),
            'unknown_rows' => $this->unknownRows,
            ...$this->totals->toArray(),
            'lines' => array_map(fn (string $rowId, array $line) => ['row_id' => $rowId, ...$line], $this->rows, $this->totals->lines),
        ];
    }
}
