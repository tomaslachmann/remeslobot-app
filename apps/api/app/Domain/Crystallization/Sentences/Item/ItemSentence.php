<?php

namespace App\Domain\Crystallization\Sentences\Item;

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

/** Položka (CONTEXT: Položka): komu a jedna položka s množstvím, jednotkou a řečenou cenou. */
final readonly class ItemSentence implements SentenceKind
{
    public const string NAME = 'item';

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
        return new SentenceSlots([SentenceSlots::WHO, 'item', 'quantity', 'unit', 'price']);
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
        return new BlockProposal(self::NAME, $block->values($this->slots()->fields));
    }
}
