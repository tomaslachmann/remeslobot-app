<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Time\SpokenTime;

/**
 * Čas v minulosti je nejasný (ADR 0042, návrh §3.3). „V minulosti“ se počítá v pásmu firmy
 * vůči času okna; čas v podzimní dvojí hodině je v minulosti až po svém posledním výskytu.
 */
final readonly class PastTimeRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $time = AppointmentTime::of($value);

        if ($time === null) {
            return null;
        }

        [, $last] = $context->timezone->day($time->day)->occurrences($time->time);

        if ($last >= $context->now) {
            return null;
        }

        $spoken = SpokenTime::of($last, $context->timezone);

        return new SlotQuestion($slot, mb_strtoupper(mb_substr($spoken, 0, 1)).mb_substr($spoken, 1).' je už pryč. Na kdy to mám dát?');
    }
}
