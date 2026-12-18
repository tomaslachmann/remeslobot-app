<?php

namespace App\Domain\Costs;

use App\Domain\Actions\Rejection;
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
     * @param  array<string, int>  $unclear  měna (prázdný řetězec = nejasná měna) => kolik nákladů nemá jistou částku nebo měnu
     * @param  array<string, int>  $withoutBase  měna => kolik účtenek nemá částku DPH, takže jejich základ bez DPH není ({@see ofBase()})
     */
    private function __construct(private array $amounts, private array $unclear, private array $withoutBase = []) {}

    /**
     * Náklady z `$costs` (dotaz už zúžený o firmu, hranici a filtry) rozdělené po měnách.
     *
     * @param  Builder<Cost>  $costs
     */
    public static function of(Builder $costs): self
    {
        return self::collect($costs, false);
    }

    /**
     * Totéž, ale částka nákladu je základ bez DPH, kde ho náklad má (plátce DPH, rozhodnutí zakladatele 24. 11. 2026
     * v #1467: „Plátce bez DPH, neplátce celkem“): celková částka minus zapsané DPH. Náklad bez zapsaného DPH vstoupí
     * celou částkou; u účtenky z fotky nebo nákladu z věty s připojenou fotkou, který DPH nemá, se to navíc spočítá
     * ({@see withoutBase()}), aby šlo říct, že základ je neúplný. Náklad z věty bez dokladu DPH nemá nikdy a celá
     * částka je tu v pořádku.
     *
     * @param  Builder<Cost>  $costs
     */
    public static function ofBase(Builder $costs): self
    {
        return self::collect($costs, true);
    }

    /**
     * @param  Builder<Cost>  $costs
     */
    private static function collect(Builder $costs, bool $base): self
    {
        $amounts = [];
        $unclear = [];
        $withoutBase = [];
        foreach ($costs->clone()->get(['total', 'currency', 'vat_amount', 'origin', 'file_id']) as $cost) {
            if ($cost->amountKnown()) {
                $currency = (string) $cost->currency;
                $amounts[$currency][] = (int) $cost->total - ($base ? (int) $cost->vat_amount : 0);
                if ($base && $cost->vat_amount === null && ($cost->origin === CostOrigin::ReceiptPhoto || $cost->file_id !== null)) {
                    $withoutBase[$currency] = ($withoutBase[$currency] ?? 0) + 1;
                }
            } else {
                $currency = $cost->currency ?? '';
                $unclear[$currency] = ($unclear[$currency] ?? 0) + 1;
            }
        }
        ksort($amounts);

        return new self($amounts, $unclear, $withoutBase);
    }

    /**
     * Měny, ve kterých jsou náklady, i jen s nejasnou částkou, abecedně; bez nákladů, jejichž měna se neví.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        $currencies = array_unique([...array_keys($this->amounts), ...array_keys(array_filter($this->unclear, fn (int $count, string $currency) => $currency !== '', ARRAY_FILTER_USE_BOTH))]);
        sort($currencies);

        return $currencies;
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

    /**
     * Součet nákladů v měně `$currency`; 0, když v ní žádný není.
     *
     * @throws Rejection když se součet nevejde do `bigint` ({@see ExactAmount::sum()})
     */
    public function sum(string $currency): int
    {
        return ExactAmount::sum($this->amountsIn($currency));
    }

    /** Kolik nákladů v měně `$currency` je, s jistou i nejasnou částkou. */
    public function count(string $currency): int
    {
        return count($this->amountsIn($currency)) + $this->unclear($currency);
    }

    /** Kolik nákladů v měně `$currency` má nejasnou částku, a tak do jejího součtu nevstoupí. */
    public function unclear(string $currency): int
    {
        return $currency === '' ? 0 : ($this->unclear[$currency] ?? 0);
    }

    /** Kolik účtenek v měně `$currency` nemá částku DPH, takže součet základů ({@see ofBase()}) je u nich z celkové částky. */
    public function withoutBase(string $currency): int
    {
        return $this->withoutBase[$currency] ?? 0;
    }

    /** Kolik nákladů má nejasnou měnu: nevstoupí do součtu žádné měny ani do výpisu s filtrem měny. */
    public function unknownCurrency(): int
    {
        return $this->unclear[''] ?? 0;
    }
}
