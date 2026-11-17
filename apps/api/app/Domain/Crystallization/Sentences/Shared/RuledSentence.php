<?php

namespace App\Domain\Crystallization\Sentences\Shared;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\SlotRules;
use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Společný základ pilotních druhů vět: pravidla nad hodnotou podle pole ({@see SlotRules})
 * a obsah bloku v pojmech druhu ({@see content()}), ze kterého modul skládá návrh. Modul dodá
 * jméno, sloty, pravidla a návrh.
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

    /** Druh bez otázek nad celým blokem; modul, který je má, metodu přepíše. */
    public function blockQuestions(Block $block): array
    {
        return [];
    }

    /**
     * Co z bloku platí pro tenhle druh: hodnoty slotů druhu (`SlotValue::$data`, prázdný slot
     * `null`) a řádky jako `lines` s `row_id`. Sloty dřívějšího druhu sem nepatří.
     *
     * @return array<string, mixed>
     */
    public function content(Block $block): array
    {
        $slots = $this->slots();
        $lines = $slots->holdsRows() ? ['lines' => $block->rowValues(array_keys($slots->rowFields))] : [];

        return [...$block->values(array_keys($slots->fields)), ...$lines];
    }
}
