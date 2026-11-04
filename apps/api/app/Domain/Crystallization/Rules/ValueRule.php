<?php

namespace App\Domain\Crystallization\Rules;

use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Deterministické pravidlo nad strukturovanou hodnotou slotu, nikdy nad textem přepisu
 * (ADR 0042). Moduly druhů vět si pravidla skládají podle polí ({@see SlotRules}).
 */
interface ValueRule
{
    /** Otázka, když hodnota není věrohodná; `null`, když je v pořádku nebo pravidlu nepatří. */
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion;
}
