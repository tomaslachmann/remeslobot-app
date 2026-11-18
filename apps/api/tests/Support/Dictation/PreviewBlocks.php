<?php

namespace Tests\Support\Dictation;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\Invoice\InvoiceSentence;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\PriceList\PriceListItem;
use App\Support\Time\LocalDate;

/**
 * Bloky a ceny firmy pro testy náhledu částek (`Totals::preview`, #115). Hodnoty slotů mají tvar,
 * jaký vrací model (`SlotValue::$data`).
 */
final class PreviewBlocks
{
    public const string VINYL = '019a0000-0000-7000-8000-000000000001';

    /** Sazby z golden fixtures #46. */
    public const array RATES = [
        ['code' => 'standard', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null],
        ['code' => 'reduced', 'rate_bp' => 1500, 'valid_from' => '2013-01-01', 'valid_until' => '2024-01-01'],
        ['code' => 'reduced', 'rate_bp' => 1200, 'valid_from' => '2024-01-01', 'valid_until' => null],
    ];

    /**
     * Blok s řádky `row_id` → (pole řádku → hodnota slotu); nejasné sloty jsou klíče slotů.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $rows
     * @param  list<string>  $unclear
     */
    public static function block(array $rows, ?string $kind = InvoiceSentence::NAME, array $unclear = []): Block
    {
        $block = new Block(sentenceKind: $kind);

        foreach ($rows as $rowId => $fields) {
            $block = $block->withRow($rowId);

            foreach ($fields as $field => $data) {
                $block = $block->with(Slot::empty(RowSlot::key($rowId, $field))->changed(new SlotValue($data)));
            }
        }

        foreach ($unclear as $key) {
            $block = $block->with($block->slot($key)->unclear(new SlotQuestion($key, 'Kolik?')));
        }

        return $block;
    }

    /**
     * Ceny firmy bez databáze.
     *
     * @param  list<PriceListItem>  $items
     * @param  list<array{code: string, rate_bp: int, valid_from: string, valid_until: string|null}>  $rates
     */
    public static function prices(array $items = [], bool $vatPayer = false, string $priceBasis = 'net', string $taxableDate = '2026-11-05', array $rates = self::RATES, ?string $freeItemVatCode = null): CompanyPrices
    {
        return new CompanyPrices($items, $priceBasis, $vatPayer, LocalDate::fromString($taxableDate), new VatRateSchedule($rates), $freeItemVatCode);
    }

    public static function item(string $id = self::VINYL, int $unitPrice = 35000, ?string $vatCode = null, string $unit = 'square_metre'): PriceListItem
    {
        return new PriceListItem(['id' => $id, 'name' => 'Pokládka vinylu', 'unit' => $unit, 'unit_price' => $unitPrice, 'vat_code' => $vatCode, 'currency' => 'CZK']);
    }

    /** @return array<string, mixed> */
    public static function listed(string $id = self::VINYL, string $said = 'vinyl'): array
    {
        return ['kind' => 'item', 'item_id' => $id, 'said_name' => $said];
    }

    /** @return array<string, mixed> */
    public static function free(string $said = 'baterie'): array
    {
        return ['kind' => 'free_item', 'said_name' => $said];
    }

    /** @return array<string, mixed> */
    public static function quantity(int|float $value): array
    {
        return ['kind' => 'number', 'value' => $value];
    }

    /** @return array<string, mixed> */
    public static function unit(string $unit): array
    {
        return ['kind' => 'unit', 'value' => $unit];
    }

    /** @return array<string, mixed> */
    public static function price(int $amount, string $relation = 'per_unit'): array
    {
        return ['kind' => 'price', 'amount' => $amount, 'relation' => $relation];
    }
}
