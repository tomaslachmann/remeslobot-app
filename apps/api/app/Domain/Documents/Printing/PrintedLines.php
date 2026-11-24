<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use LogicException;
use stdClass;

/**
 * Položky, rekapitulace DPH a součty tištěného dokladu ze snímku součtů (`documents.totals`, tvar
 * `ComputedTotals::toArray()`) a z řádků `document_lines`. Nic nepřepočítává, částky jen zapíše tak, jak je čte
 * člověk: tisíce mezerou, haléře jen když jsou ({@see SpokenAmount}).
 *
 * Rekapitulaci DPH tiskne jen plátce (§ 29 ZDPH); doklad neplátce ji nemá (#1449, design sekce 19).
 */
final readonly class PrintedLines
{
    /**
     * @param  array<string, mixed>  $totals  snímek součtů vystaveného dokladu
     * @param  string  $currency  měna položek dokladu
     */
    public function __construct(private array $totals, private string $currency) {}

    /**
     * Položky v pořadí dokladu. `unit_price` a `amount` jsou cena a částka tak, jak je zadává základ ceny dokladu;
     * `unit_price_net`, `base`, `vat` a `total` jsou rozdělení podle rekapitulace.
     *
     * @param  list<stdClass>  $lines  řádky `document_lines` v pořadí `position`
     * @return list<array{name: string, quantity: string, unit: string, unit_price: string, unit_price_net: string, vat_rate: string, amount: string, base: string, vat: string, total: string}>
     */
    public function lines(array $lines): array
    {
        $computed = $this->list('lines');
        if (count($computed) !== count($lines)) {
            throw new LogicException('Snímek součtů nemá částky ke všem položkám dokladu.');
        }

        return array_map(fn (stdClass $line, array $amounts) => [
            'name' => self::column($line, 'name'),
            'quantity' => Quantity::fromDecimal(self::column($line, 'quantity'))->spoken(),
            'unit' => Unit::from(self::column($line, 'unit'))->label(),
            'unit_price' => SpokenAmount::number((int) self::column($line, 'unit_price')),
            'unit_price_net' => SpokenAmount::number($this->int($amounts, 'unit_price_net')),
            'vat_rate' => self::rate($this->int($amounts, 'vat_rate_bp')),
            'amount' => SpokenAmount::number($this->int($amounts, 'amount')),
            'base' => SpokenAmount::number($this->int($amounts, 'base')),
            'vat' => SpokenAmount::number($this->int($amounts, 'vat')),
            'total' => SpokenAmount::number($this->int($amounts, 'total')),
        ], $lines, $computed);
    }

    /**
     * Řádky rekapitulace DPH po režimech a sazbách; u neplátce žádné.
     *
     * @return list<array{vat_rate: string, base: string, vat: string, total: string}>
     */
    public function recap(bool $vatPayer): array
    {
        return $vatPayer ? array_map(fn (array $row) => [
            'vat_rate' => self::rate($this->int($row, 'vat_rate_bp')),
            'base' => SpokenAmount::number($this->int($row, 'base')),
            'vat' => SpokenAmount::number($this->int($row, 'vat')),
            'total' => SpokenAmount::number($this->int($row, 'total')),
        ], $this->list('recap')) : [];
    }

    /**
     * Součty dokladu; zaokrouhlení hotovosti je samostatný řádek, bez zaokrouhlení `null`.
     *
     * @return array{base: string, vat: string, total: string, cash_rounding: string|null, payable: string}
     */
    public function sums(): array
    {
        $rounding = $this->int($this->totals, 'cash_rounding');

        return [
            'base' => SpokenAmount::of($this->int($this->totals, 'base'), $this->currency),
            'vat' => SpokenAmount::of($this->int($this->totals, 'vat'), $this->currency),
            'total' => SpokenAmount::of($this->int($this->totals, 'total'), $this->currency),
            'cash_rounding' => $rounding === 0 ? null : SpokenAmount::of($rounding, $this->currency),
            'payable' => SpokenAmount::of($this->int($this->totals, 'payable'), $this->currency),
        ];
    }

    /** Sazba v basis pointech jako procenta: 2100 je „21 %“, 1250 „12,5 %“ (celými čísly, ADR 0039). */
    private static function rate(int $basisPoints): string
    {
        $fraction = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return intdiv($basisPoints, 100).($fraction === '' ? '' : ','.$fraction).' %';
    }

    /** Sloupec řádku `document_lines` jako text (Postgres vrací `numeric` i `bigint` jako číslo nebo řetězec). */
    private static function column(stdClass $line, string $column): string
    {
        $value = $line->{$column} ?? null;

        return is_string($value) || is_int($value) ? (string) $value : throw new LogicException("Položka dokladu nemá {$column}.");
    }

    /** @return list<array<string, mixed>> */
    private function list(string $key): array
    {
        $list = $this->totals[$key] ?? null;
        if (! is_array($list) || ! array_is_list($list)) {
            throw new LogicException("Snímek součtů nemá seznam {$key}.");
        }

        /** @var list<array<string, mixed>> $items */
        $items = array_map(fn (mixed $item) => is_array($item) ? $item : throw new LogicException("Snímek součtů má poškozený seznam {$key}."), $list);

        return $items;
    }

    /** @param  array<string, mixed>  $values */
    private function int(array $values, string $key): int
    {
        return is_int($values[$key] ?? null) ? $values[$key] : throw new LogicException("Snímek součtů nemá částku {$key}.");
    }
}
