<?php

namespace App\Domain\Crystallization\Sentences\Invoice;

use App\Domain\Crystallization\Rules\Quantity\NonPositiveQuantityRule;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Values\Number\NumberValue;

/**
 * Faktura (CONTEXT: Faktura): komu a řádky s položkou (z ceníku i volnou), množstvím, jednotkou
 * a řečenou cenou. Zakázka slot není, určí ji návrh (#269).
 */
final readonly class InvoiceSentence extends RuledSentence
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

    protected function rules(): array
    {
        return ['quantity' => [new NonPositiveQuantityRule]];
    }
}
