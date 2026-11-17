<?php

namespace App\Domain\Crystallization\Rules\Price;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\CheckedSentence;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotState;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\PriceList\PriceListItem;

/**
 * Řečená cena u položky ceníku (návrh §3.4, #1162): když se řečená cena za jednotku liší od ceny
 * potvrzené položky ceníku, kód nic nepřepočítá a slot ceny je nejasný s otázkou „Kterou cenu?“
 * a třemi možnostmi ({@see PriceOrigin}): cena ceníku, řečená cena jednorázově, změnit ceník.
 * Pásmo věrohodnosti se nepoužívá. Porovnává jen strukturované hodnoty řádku (položka, jednotka,
 * cena); jiná řečená jednotka je jiná položka ({@see PriceListItem::matchesUnit()}).
 *
 * Řádek s nejasnou položkou nebo cenou čeká na odpověď na tu otázku; cena, kterou řemeslník už
 * zvolil (má `origin`), se znovu neptá. Kontrola pro {@see CheckedSentence}; čte ceník ve firmě
 * z kontextu.
 */
final readonly class SaidPriceCheck
{
    public function __construct(private ValueKinds $values) {}

    public function checked(Block $block): Block
    {
        foreach ($block->rows() as $rowId) {
            $question = $this->question($block, $rowId);

            if ($question !== null) {
                $block = $block->with($block->slot($question->slot)->unclear($question));
            }
        }

        return $block;
    }

    private function question(Block $block, string $rowId): ?SlotQuestion
    {
        $itemSlot = $block->slot(RowSlot::key($rowId, 'item'));
        $priceSlot = $block->slot(RowSlot::key($rowId, 'price'));
        $price = $priceSlot->value;

        if ($itemSlot->value === null || $price === null || $itemSlot->state === SlotState::Unclear || $priceSlot->state === SlotState::Unclear
            || PriceOrigin::of($price->data) !== null || ($price->data['relation'] ?? null) !== PriceValue::PER_UNIT) {
            return null;
        }
        $amount = $price->data['amount'] ?? null;
        $itemId = $this->values->reference($itemSlot->value)?->id;
        $item = $itemId === null ? null : PriceListItem::confirmed()->find($itemId);
        $unit = $block->slot(RowSlot::key($rowId, 'unit'))->value?->data['value'] ?? null;

        if ($item === null || ! is_int($amount) || $item->unit_price === $amount || ! $item->matchesUnit(is_string($unit) ? $unit : null)) {
            return null;
        }

        return new SlotQuestion($priceSlot->key, sprintf(
            '%s: v ceníku %s za %s, v diktátu %s. Kterou cenu?',
            $item->name,
            SpokenAmount::of($item->unit_price, $item->currency),
            $item->unit->label(),
            SpokenAmount::of($amount, $item->currency),
        ), [
            self::option($price, $item->unit_price, PriceOrigin::PriceList),
            self::option($price, $amount, PriceOrigin::Said),
            self::option($price, $amount, PriceOrigin::PriceListChange),
        ]);
    }

    private static function option(SlotValue $price, int $amount, PriceOrigin $origin): SlotValue
    {
        return new SlotValue(['amount' => $amount, PriceOrigin::FIELD => $origin->value] + $price->data);
    }
}
