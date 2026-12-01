<?php

namespace App\Domain\Costs;

use App\Domain\Documents\Totals\ExactAmount;
use Illuminate\Database\Eloquent\Builder;

/**
 * Součet nákladů po měnách (#1543): sdílený pro součet v šuplíku (`costs`, míra `spent`) i pro „kolik zbývá na
 * práci“ (#1467). Částky jsou zapsané údaje nákladu v nejmenší jednotce měny; kód je jen sčítá stejnou
 * celočíselnou aritmetikou jako doklady ({@see ExactAmount}), daň ani odpočet nepočítá.
 *
 * Měny se nikdy nesčítají dohromady ani nepřevádějí: každá má vlastní součet. Náklad s nejasnou částkou nebo
 * měnou do součtu nevstoupí, jen se spočítá, aby to šlo říct.
 */
final readonly class CostTotals
{
    /**
     * @param  array<string, list<int>>  $amounts  měna => částky nákladů s jistou částkou
     * @param  array<string, int>  $unclear  měna (prázdný řetězec = nejasná měna) => kolik nákladů nemá jistou částku
     */
    private function __construct(private array $amounts, private array $unclear) {}

    /**
     * Náklady z `$costs` (dotaz už zúžený o firmu, hranici a filtry) rozdělené po měnách.
     *
     * @param  Builder<Cost>  $costs
     */
    public static function of(Builder $costs): self
    {
        $amounts = [];
        $unclear = [];
        foreach ($costs->clone()->get(['total', 'currency']) as $cost) {
            if ($cost->amountKnown()) {
                $amounts[(string) $cost->currency][] = (int) $cost->total;
            } else {
                $currency = $cost->currency ?? '';
                $unclear[$currency] = ($unclear[$currency] ?? 0) + 1;
            }
        }
        ksort($amounts);

        return new self($amounts, $unclear);
    }

    /**
     * Měny, ve kterých jsou náklady s jistou částkou, abecedně.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        return array_keys($this->amounts);
    }

    /**
     * Částky nákladů v měně `$currency`, každý náklad jednou.
     *
     * @return list<int>
     */
    public function amountsIn(string $currency): array
    {
        return $this->amounts[$currency] ?? [];
    }

    /** Součet nákladů v měně `$currency`; 0, když v ní žádný není. */
    public function sum(string $currency): int
    {
        return ExactAmount::sum($this->amountsIn($currency));
    }

    /**
     * Kolik nákladů do součtu v `$currency` nevstoupilo, protože jejich částka nebo měna je nejasná: v té měně
     * s nejasnou částkou a ty, u kterých se měna neví (mohou patřit do kterékoli).
     */
    public function unclear(string $currency): int
    {
        return ($this->unclear[$currency] ?? 0) + ($currency === '' ? 0 : ($this->unclear[''] ?? 0));
    }
}
