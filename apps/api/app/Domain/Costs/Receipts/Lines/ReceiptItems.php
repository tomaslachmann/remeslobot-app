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
 * a nákupní cenu za jednotku i celkem ({@see SpokenAmount}): podklad, ne prodejní cena. Prázdný údaj je nejasný
 * (`unclear`). Kde je položka přeúčtovaná (`rebilled`: „v konceptu faktury“, „na faktuře 2026-0012“), řekne jedno
 * pravidlo {@see BilledCosts}; náklad přeúčtovaný celý, bez položky účtenky, nese `rebilled` u nákladu. Volá se ve
 * firmě nákladu.
 *
 * @phpstan-import-type StoredLine from ReceiptLines
 */
final class ReceiptItems
{
    /** Nejasné údaje položky pod názvy polí tohoto tvaru. */
    private const array PURCHASE = ['unit_price' => 'purchase_unit_price', 'total' => 'purchase_total'];

    /**
     * Položky dokladu, který náklad `$cost` má teď, a kde je přeúčtovaný celý.
     *
     * @return array{receipt_items: list<array<string, mixed>>, rebilled: ?string}
     */
    public static function of(Cost $cost): array
    {
        $lines = $cost->file_id === null ? [] : ReceiptLines::stored($cost->id, $cost->file_id);
        $whole = array_values(array_filter(BilledCosts::lines([$cost->id]), fn (array $billed) => $billed['receipt_line_id'] === null));

        return ['receipt_items' => self::items($cost->id, $lines, $cost->currency), 'rebilled' => $whole === [] ? null : BilledCosts::place($whole[0])];
    }

    /**
     * @param  list<StoredLine>  $lines  uložené položky účtenky nákladu `$costId`
     * @return list<array<string, mixed>>
     */
    public static function items(string $costId, array $lines, ?string $currency): array
    {
        if ($lines === []) {
            return [];
        }
        // Podle položky účtenky; náklad přeúčtovaný celý (klíč '') nese každá jeho položka.
        $billed = [];
        foreach (BilledCosts::lines([$costId]) as $line) {
            $billed[(string) $line['receipt_line_id']] ??= BilledCosts::place($line);
        }
        $items = [];
        foreach ($lines as $line) {
            $place = $billed[strtolower($line['id'])] ?? $billed[''] ?? null;
            $items[] = [
                'item' => $line['position'],
                'name' => $line['name'],
                'quantity' => $line['quantity'] === null ? null : Quantity::fromDecimal($line['quantity'])->spoken(),
                'unit' => $line['unit'] === null ? null : Unit::from($line['unit'])->label(),
                'purchase_unit_price' => SpokenAmount::inCurrency($line['unit_price'], $currency),
                'purchase_total' => SpokenAmount::inCurrency($line['total'], $currency),
                ...($line['unclear'] === [] ? [] : ['unclear' => array_map(fn (string $field) => self::PURCHASE[$field] ?? $field, $line['unclear'])]),
                ...($place === null ? [] : ['rebilled' => $place]),
            ];
        }

        return $items;
    }
}
