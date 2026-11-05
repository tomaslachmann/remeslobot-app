<?php

namespace App\Domain\Crystallization\Sentences\Appointment;

use App\Domain\Crystallization\Rules\Time\NightTimeRule;
use App\Domain\Crystallization\Rules\Time\PastTimeRule;
use App\Domain\Crystallization\Rules\Time\UnreadableTimeRule;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Values\AppointmentKind\AppointmentKindValue;
use App\Domain\Crystallization\Values\Day\DayValue;
use App\Domain\Crystallization\Values\Text\TextValue;
use App\Domain\Crystallization\Values\Time\TimeValue;

/**
 * Termín (CONTEXT: Termín): s kým, zaměření nebo práce, odkdy dokdy (den s časem, nebo jen den)
 * a k čemu, jak to řemeslník řekl.
 *
 * TODO(#269): délku při prázdném konci, zakázku a konec před začátkem (vztah dvou slotů, ne
 * pravidlo nad hodnotou) řeší návrh termínu.
 */
final readonly class AppointmentSentence extends RuledSentence
{
    public const string NAME = 'appointment';

    public function name(): string
    {
        return self::NAME;
    }

    public function slots(): SentenceSlots
    {
        $when = [TimeValue::NAME, DayValue::NAME];

        return new SentenceSlots([
            ...SharedSlots::WHO,
            'kind' => [AppointmentKindValue::NAME],
            'time' => $when,
            'end' => $when,
            'about' => [TextValue::NAME],
        ], [], [...SharedSlots::WHO_LABEL, 'kind' => 'druh', 'time' => 'kdy', 'end' => 'dokdy', 'about' => 'k čemu']);
    }

    protected function rules(): array
    {
        $when = [new UnreadableTimeRule, new NightTimeRule, new PastTimeRule];

        return ['time' => $when, 'end' => $when];
    }
}
