<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\VatModes\VatMode;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;
use LogicException;
use stdClass;

/**
 * Položky, rekapitulace DPH a součty tištěného dokladu ze snímku součtů (`documents.totals`, tvar
 * `ComputedTotals::toArray()`) a z řádků `document_lines`. Nic nepřepočítává, částky jen zapíše tak, jak je čte
 * člověk: tisíce mezerou, haléře jen když jsou ({@see SpokenAmount}), nezlomitelně a s „−“ ({@see Typeset}).
 *
 * DPH tiskne jen plátce (§ 29 ZDPH): u neplátce jsou všechna pole DPH `null` a rekapitulace prázdná, rozhoduje
 * o tom jediné místo {@see taxed()} (#1449, design sekce 19). Sazbu a daň položky i řádku rekapitulace dává režim
 * DPH ({@see VatMode::printedRate()}); režim bez daně má sazbu i daň `null`.
 */
final readonly class PrintedLines
{
    /**
     * @param  array<string, mixed>  $totals  snímek součtů vystaveného dokladu
     * @param  string  $currency  měna položek dokladu
     * @param  bool  $vatPayer  je dodavatel plátce DPH (ze snímku vystavení)
     */
    public function __construct(private array $totals, private string $currency, private bool $vatPayer) {}

    /**
     * Položky v pořadí dokladu. `unit_price` a `amount` jsou cena a částka tak, jak je zadává základ ceny dokladu;
     * `unit_price_net`, `base`, `vat` a `total` jsou rozdělení podle rekapitulace.
     *
     * @param  list<stdClass>  $lines  řádky `document_lines` v pořadí `position`
     * @return list<array{name: string, quantity: string, unit: string, unit_price: string, unit_price_net: string|null, vat_rate: string|null, amount: string, base: string|null, vat: string|null, total: string}>
     */
    public function lines(array $lines): array
    {
        $computed = $this->list('lines');
        if (count($computed) !== count($lines)) {
            throw new LogicException('Snímek součtů nemá částky ke všem položkám dokladu.');
        }
        $modes = VatModes::registered();

        return array_map(function (stdClass $line, array $amounts) use ($modes): array {
            $rate = $modes->get(self::column($line, 'vat_mode'))->printedRate($this->int($amounts, 'vat_rate_bp'));

            return [
                // Název je na dokladu jeden odstavec: konce řádků (diktát, seznam materiálu) jsou mezery (review #1469).
                'name' => str_replace(["\r\n", "\r", "\n"], ' ', self::column($line, 'name')),
                'quantity' => Typeset::number(Quantity::fromDecimal(self::column($line, 'quantity'))->spoken()),
                'unit' => Unit::from(self::column($line, 'unit'))->label(),
                'unit_price' => self::number((int) self::column($line, 'unit_price')),
                'unit_price_net' => $this->taxed(self::number($this->int($amounts, 'unit_price_net'))),
                'vat_rate' => $this->taxed($rate === null ? null : Typeset::number($rate)),
                'amount' => self::number($this->int($amounts, 'amount')),
                'base' => $this->taxed(self::number($this->int($amounts, 'base'))),
                'vat' => $this->taxed($rate === null ? null : self::number($this->int($amounts, 'vat'))),
                'total' => self::number($this->int($amounts, 'total')),
            ];
        }, $lines, $computed);
    }

    /**
     * Řádky rekapitulace DPH po režimech a sazbách; `label` je popis režimu ({@see VatMode::printedLabel()}),
     * který rozliší řádky režimů bez daně. U neplátce žádné.
     *
     * @return list<array{label: string|null, vat_rate: string|null, base: string, vat: string|null, total: string}>
     */
    public function recap(): array
    {
        if (! $this->vatPayer) {
            return [];
        }

        return array_map(function (array $row): array {
            $mode = self::mode($row);
            $rate = $mode->printedRate($this->int($row, 'vat_rate_bp'));

            return [
                'label' => $mode->printedLabel(),
                'vat_rate' => $rate === null ? null : Typeset::number($rate),
                'base' => self::number($this->int($row, 'base')),
                'vat' => $rate === null ? null : self::number($this->int($row, 'vat')),
                'total' => self::number($this->int($row, 'total')),
            ];
        }, $this->list('recap'));
    }

    /**
     * Součty dokladu; `null` je řádek, který se netiskne (review #1456 a #1469):
     * - základ a DPH u neplátce a u dokladu bez řádku rekapitulace s daní (jen § 92e, jen osvobozené plnění);
     * - celkem, když se rovná částce k úhradě (tiskne se jen se zaokrouhlením hotovosti);
     * - zaokrouhlení hotovosti, když není.
     *
     * @return array{base: string|null, vat: string|null, total: string|null, cash_rounding: string|null, payable: string}
     */
    public function sums(): array
    {
        $rounding = $this->int($this->totals, 'cash_rounding');
        $total = $this->int($this->totals, 'total');
        $taxed = array_filter($this->list('recap'), fn (array $row) => self::mode($row)->printedRate($this->int($row, 'vat_rate_bp')) !== null) !== [];

        return [
            'base' => $taxed ? $this->taxed($this->money($this->int($this->totals, 'base'))) : null,
            'vat' => $taxed ? $this->taxed($this->money($this->int($this->totals, 'vat'))) : null,
            'total' => $total === $this->int($this->totals, 'payable') ? null : $this->money($total),
            'cash_rounding' => $rounding === 0 ? null : $this->money($rounding),
            'payable' => $this->money($this->int($this->totals, 'payable')),
        ];
    }

    /** @param  array<string, mixed>  $row  řádek rekapitulace snímku součtů */
    private static function mode(array $row): VatMode
    {
        return VatModes::registered()->get(is_string($row['vat_mode'] ?? null) ? $row['vat_mode'] : throw new LogicException('Snímek součtů nemá režim DPH řádku rekapitulace.'));
    }

    /** Jediné místo pravidla „neplátce DPH na dokladu neuvádí“ (§ 108 odst. 1 písm. i ZDPH). */
    private function taxed(?string $value): ?string
    {
        return $this->vatPayer ? $value : null;
    }

    /** Částka s měnou: „1 000,50 Kč“. */
    private function money(int $amount): string
    {
        return Typeset::number(SpokenAmount::of($amount, $this->currency));
    }

    /** Částka v tabulce bez měny: „1 000,50“. */
    private static function number(int $amount): string
    {
        return Typeset::number(SpokenAmount::number($amount));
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
