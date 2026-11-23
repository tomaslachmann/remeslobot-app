<?php

namespace App\Domain\Crystallization\Sentences\Invoice;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Price\PriceRelationUnclearRule;
use App\Domain\Crystallization\Rules\Quantity\NonPositiveQuantityRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\PricedSentence;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Values\Number\NumberValue;

/**
 * Faktura (CONTEXT: Faktura): komu a řádky s položkou (z ceníku i volnou), množstvím, jednotkou
 * a řečenou cenou. Zakázka slot není, určí ji návrh.
 *
 * TODO(#1160): návrh faktury (zakázka jako u termínu: jediná otevřená, jinak otázka) až s vystavením
 * dokladu; do té doby hotový blok faktury návrh nemá. Návrh ponese u řádků z ceníku položku a cenu náhledu
 * (`TotalsPreview::$listPrices`) a akce, která ho přijme, je před vznikem dokladu porovná s ceníkem
 * (`PriceListCheck::assertCurrent()`, #99).
 *
 * Řádky faktury jsou řádky dokladu, blok má náhled částek ({@see PricedSentence}).
 */
final readonly class InvoiceSentence extends RuledSentence implements PricedSentence
{
    public const string NAME = 'invoice';

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots(SharedSlots::WHO, [...SharedSlots::PRICED_ROW, 'quantity' => [NumberValue::NAME]], [...SharedSlots::WHO_LABEL, ...SharedSlots::PRICED_ROW_LABELS, 'quantity' => 'množství']);
    }

    /** @return list<BlockProposal> */
    public function proposals(Block $block): array
    {
        return [];
    }

    protected function rules(): array
    {
        return ['quantity' => [new NonPositiveQuantityRule], 'price' => [new PriceRelationUnclearRule]];
    }
}
