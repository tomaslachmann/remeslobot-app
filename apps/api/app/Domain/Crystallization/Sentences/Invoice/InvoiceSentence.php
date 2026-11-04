<?php

namespace App\Domain\Crystallization\Sentences\Invoice;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Quantity\NonPositiveQuantityRule;
use App\Domain\Crystallization\Rules\SlotRules;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\Clear\ClearValue;
use App\Domain\Crystallization\Values\Item\ItemValue;
use App\Domain\Crystallization\Values\Number\NumberValue;
use App\Domain\Crystallization\Values\Person\PersonValue;
use App\Domain\Crystallization\Values\Price\PriceValue;
use App\Domain\Crystallization\Values\Unit\UnitValue;

/** Faktura (CONTEXT: Faktura): komu a řádky s položkou, množstvím, jednotkou a řečenou cenou. */
final readonly class InvoiceSentence implements SentenceKind
{
    public const string NAME = 'invoice';

    private const array ROW_FIELDS = ['item', 'quantity', 'unit', 'price'];

    private SlotRules $rules;

    public function __construct()
    {
        $this->rules = new SlotRules(['quantity' => [new NonPositiveQuantityRule]]);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        return new SentenceSlots([SentenceSlots::WHO], self::ROW_FIELDS);
    }

    public function valueKinds(): array
    {
        return [PersonValue::NAME, ItemValue::NAME, NumberValue::NAME, UnitValue::NAME, PriceValue::NAME, ClearValue::NAME];
    }

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        return $this->rules->questionFor($slot, $value, $context);
    }

    public function proposal(Block $block): BlockProposal
    {
        return new BlockProposal(self::NAME, [
            ...$block->values($this->slots()->fields),
            'lines' => $block->rowValues(self::ROW_FIELDS),
        ]);
    }
}
