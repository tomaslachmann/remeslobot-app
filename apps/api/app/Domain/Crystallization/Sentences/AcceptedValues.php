<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Delta\SlotChange;
use App\Domain\Crystallization\Delta\SlotEntries;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Hlídá, že hodnota v okně je druhu, který její slot bere ({@see SentenceSlots::accepts()}).
 * Změnu s hodnotou cizího druhu a takovou možnost otázky zahodí jako `wrong_value_kind`;
 * smazání smí do každého slotu. Sloty, které druh věty nemá nebo které vyplní jen kód, nechá na
 * `unknown_slot`, a slot
 * uvedený víckrát na `conflicting_entries` (rozpor má přednost, {@see SlotEntries::repeated()}).
 */
final class AcceptedValues
{
    /**
     * @param  list<SlotChange>  $changes  včetně hodnot nových řádků
     * @param  list<SlotQuestion>  $questions
     * @return array{list<SlotChange>, list<SlotQuestion>, list<DiscardedEntry>}
     */
    public static function filter(SentenceSlots $slots, array $changes, array $questions): array
    {
        $discarded = [];
        $kept = [];
        $repeated = SlotEntries::repeated(array_map(fn (SlotChange $change) => $change->slot, $changes));

        foreach ($changes as $change) {
            if ($change->value === null || isset($repeated[$change->slot]) || ! $slots->modelHolds($change->slot) || $slots->accepts($change->slot, $change->value)) {
                $kept[] = $change;
            } else {
                $discarded[] = new DiscardedEntry($change->slot, DiscardReason::WrongValueKind);
            }
        }

        $asked = [];
        $repeatedQuestions = SlotEntries::repeated(array_map(fn (SlotQuestion $question) => $question->slot, $questions));

        foreach ($questions as $question) {
            $options = $slots->modelHolds($question->slot) && ! isset($repeatedQuestions[$question->slot])
                ? array_values(array_filter($question->options, fn ($option) => $slots->accepts($question->slot, $option)))
                : $question->options;

            if (count($options) < count($question->options)) {
                $discarded[] = new DiscardedEntry($question->slot, DiscardReason::WrongValueKind);
            }

            $asked[] = $question->withOptions($options);
        }

        return [$kept, $asked, $discarded];
    }
}
