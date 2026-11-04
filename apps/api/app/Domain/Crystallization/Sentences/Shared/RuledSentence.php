<?php

namespace App\Domain\Crystallization\Sentences\Shared;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\SlotRules;
use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Společný základ pilotních druhů vět: pravidla nad hodnotou podle pole ({@see SlotRules})
 * a návrh ze slotů druhu, řádky jako `lines` s `row_id`. Modul dodá jméno, sloty a pravidla;
 * druh, který potřebuje jiný obsah návrhu, přepíše {@see proposal()}.
 */
abstract readonly class RuledSentence implements SentenceKind
{
    /**
     * Pravidla podle pole slotu (u řádku podle pole řádku).
     *
     * @return array<string, list<ValueRule>>
     */
    abstract protected function rules(): array;

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        return (new SlotRules($this->rules()))->questionFor($slot, $value, $context);
    }

    public function proposal(Block $block): BlockProposal
    {
        $slots = $this->slots();
        $lines = $slots->holdsRows() ? ['lines' => $block->rowValues(array_keys($slots->rowFields))] : [];

        return new BlockProposal($this->name(), [...$block->values(array_keys($slots->fields)), ...$lines]);
    }
}
