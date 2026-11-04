<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Čas 0:00–5:59 je vždy nejasný s možnostmi „v noci“ (beze změny) a „odpoledne“ (+ 12 h)
 * (ADR 0042, návrh §3.3). Pracuje jen s časem, který vrátil model.
 */
final readonly class NightTimeRule implements ValueRule
{
    /** Od tohoto času (6:00) už čas není noční. */
    private const int MORNING = 6 * 3600;

    private const int HALF_DAY = 12 * 3600;

    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        $time = AppointmentTime::of($value);
        $seconds = $time?->time->secondsSinceMidnight();

        if ($seconds === null || $seconds >= self::MORNING) {
            return null;
        }

        $afternoon = $seconds + self::HALF_DAY;

        return new SlotQuestion(
            $slot,
            'Myslíš '.AppointmentTime::spoken($seconds).' v noci, nebo '.AppointmentTime::spoken($afternoon).'?',
            [$value, new SlotValue(['time' => AppointmentTime::value($afternoon)] + $value->data)],
        );
    }
}
