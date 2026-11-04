<?php

namespace App\Domain\Crystallization\Rules;

use App\Domain\Crystallization\Rows\RowSlot;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Pravidla nad hodnotou podle pole slotu, jak si je skládá modul druhu věty. Slot v řádku
 * dostane pravidla svého pole (`rows[r1].quantity` → `quantity`). Platí první otázka.
 */
final readonly class SlotRules
{
    /** @param  array<string, list<ValueRule>>  $byField */
    public function __construct(private array $byField) {}

    public function questionFor(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        foreach ($this->byField[RowSlot::field($slot) ?? $slot] ?? [] as $rule) {
            $question = $rule->question($slot, $value, $context);

            if ($question !== null) {
                return $question;
            }
        }

        return null;
    }
}
