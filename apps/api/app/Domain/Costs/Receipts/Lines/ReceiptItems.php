<?php

namespace App\Domain\Costs\Receipts\Lines;

use App\Domain\Costs\Cost;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Quantity\Quantity;
use App\Domain\Units\Unit;

/**
 * Položky účtenky nákladu pro Báru (#1465), jeden tvar pro čtení nákladu (`get_record`) i `read_receipt`: číslo položky
 * na účtence (`item`, jím položku vybere do faktury; ID drží server), název, množství s jednotkou, jak se říkají,
 * a nákupní cenu za jednotku i celkem ({@see SpokenAmount}): podklad, ne prodejní cena, s údajem, jestli je s DPH
 * (`purchase_vat`, {@see ReceiptLinesVat}). Prázdný údaj je nejasný
 * (`unclear`). Kde je položka přeúčtovaná (`rebilled`: „v konceptu faktury“, „na faktuře 2026-0012“), řekne jedno
 * pravidlo {@see BilledCosts}; náklad přeúčtovaný celý, bez položky účtenky, nese `rebilled` u nákladu.
 * Nepřeúčtovaná položka nákladu „jen náklad“ nese `cost_only` (#1466). Volá se ve firmě nákladu.
 *
 * @phpstan-import-type StoredLine from ReceiptLines
 * @phpstan-import-type Billed from BilledCosts
 */
final class ReceiptItems
{
    /** Nejasné údaje položky pod názvy polí tohoto tvaru. */
    private const array PURCHASE = ['unit_price' => 'purchase_unit_price', 'total' => 'purchase_total'];

    /**
     * Položky dokladu, který náklad `$cost` má teď, kde je přeúčtovaný celý, a když řemeslník řekl „jen náklad“, i to
     * (`cost_only`, #1466; jinak údaj chybí). U dokladu, jehož položky zatím nikdo nečetl, i `file_id`, se kterým je přečte
     * `read_receipt` (review #2180 L4).
     *
     * @return array{receipt_items: list<array<string, mixed>>, rebilled: ?string, cost_only?: true, file_id?: string}
     */
    public static function of(Cost $cost): array
    {
        $lines = $cost->file_id === null ? [] : ReceiptLines::stored($cost->id, $cost->file_id);
        $billed = BilledCosts::lines([$cost->id]);
        $whole = array_values(array_filter($billed, fn (array $line) => $line['receipt_line_id'] === null));

        return ['receipt_items' => self::items($cost, $lines, $billed), 'rebilled' => $whole === [] ? null : BilledCosts::place($whole[0]), ...($cost->cost_only ? ['cost_only' => true] : []), ...($lines === [] && $cost->file_id !== null ? ['file_id' => $cost->file_id] : [])];
    }

    /**
     * @param  list<StoredLine>  $lines  uložené položky účtenky nákladu `$cost`
     * @param  ?list<Billed>  $billed  přeúčtované položky nákladu, když je volající už má ({@see BilledCosts::lines()})
     * @return list<array<string, mixed>>
     */
    public static function items(Cost $cost, array $lines, ?array $billed = null): array
    {
        if ($lines === []) {
            return [];
        }
        // Podle položky účtenky; náklad přeúčtovaný celý (klíč '') nese každá jeho položka.
        $places = [];
        foreach ($billed ?? BilledCosts::lines([$cost->id]) as $line) {
            $places[(string) $line['receipt_line_id']] ??= BilledCosts::place($line);
        }
        $vat = ReceiptLinesVat::of($cost, $lines);
        $items = [];
        foreach ($lines as $line) {
            $place = $places[strtolower($line['id'])] ?? $places[''] ?? null;
            $items[] = [
                'item' => $line['position'],
                'name' => $line['name'],
                'quantity' => $line['quantity'] === null ? null : Quantity::fromDecimal($line['quantity'])->spoken(),
                'unit' => $line['unit'] === null ? null : Unit::from($line['unit'])->label(),
                'purchase_unit_price' => SpokenAmount::inCurrency($line['unit_price'], $cost->currency),
                'purchase_total' => SpokenAmount::inCurrency($line['total'], $cost->currency),
                'purchase_vat' => $vat,
                ...($line['unclear'] === [] ? [] : ['unclear' => array_map(fn (string $field) => self::PURCHASE[$field] ?? $field, $line['unclear'])]),
                ...($place === null ? ($cost->cost_only ? ['cost_only' => true] : []) : ['rebilled' => $place]),
            ];
        }

        return $items;
    }
}
