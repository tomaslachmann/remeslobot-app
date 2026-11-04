<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Str;

/**
 * Čas v minulosti je nejasný (ADR 0042, návrh §3.3). „V minulosti“ se počítá v pásmu firmy
 * vůči času okna: den s časem po posledním výskytu (podzimní dvojí hodina), den bez času,
 * když je před dnešním dnem firmy.
 */
final readonly class PastTimeRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $time = AppointmentTime::of($value);

        if ($time === null || ! $time->isPast($context)) {
            return null;
        }

        $last = $time->lastInstant($context);
        $spoken = $last === null
            ? SpokenTime::day($time->day).' už bylo'
            : SpokenTime::of($last, $context->timezone).' je už pryč';

        return new SlotQuestion($slot, Str::ucfirst($spoken).'. Na kdy to mám dát?');
    }
}
