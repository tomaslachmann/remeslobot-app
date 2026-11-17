<?php

namespace App\Domain\Dictation\Answers;

use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\Slot;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Slot s hodnotou z odpovědi řemeslníka. Pravidla druhu věty nad hodnotou proběhnou znovu, stejně
 * jako ve stabilizátoru: hodnota, kterou pravidlo nebere, je nejasný slot s novou otázkou. Otázku,
 * na kterou řemeslník právě odpověděl (volba „v noci“ u času 3:00), pravidlo znovu nepoloží. Slot
 * bez otázky je zamčený: rozhodl řemeslník a kód ho už nezmění. Prázdný slot zůstane prázdný.
 */
final class AnsweredSlot
{
    /** @param  SlotQuestion|null  $answered  otázka slotu, na kterou řemeslník odpověděl */
    public static function settle(Slot $next, SentenceKind $kind, ValueContext $context, ?SlotQuestion $answered): Slot
    {
        if ($next->value === null) {
            return $next;
        }
        $question = $kind->questionFor($next->key, $next->value, $context);

        return $question === null || ($answered !== null && $question->toArray() == $answered->toArray()) ? $next->locked() : $next->unclear($question);
    }
}
