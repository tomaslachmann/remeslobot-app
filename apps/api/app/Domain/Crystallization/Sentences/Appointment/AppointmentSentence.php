<?php

namespace App\Domain\Crystallization\Sentences\Appointment;

use App\Domain\Calendar\AppointmentKind;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Rules\Time\AppointmentTime;
use App\Domain\Crystallization\Rules\Time\NightTimeRule;
use App\Domain\Crystallization\Rules\Time\PastTimeRule;
use App\Domain\Crystallization\Rules\Time\UnreadableTimeRule;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Sentences\Shared\RuledSentence;
use App\Domain\Crystallization\Sentences\Shared\SharedSlots;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Crystallization\Values\AppointmentKind\AppointmentKindValue;
use App\Domain\Crystallization\Values\Day\DayValue;
use App\Domain\Crystallization\Values\Job\JobValue;
use App\Domain\Crystallization\Values\NewJob\NewJobValue;
use App\Domain\Crystallization\Values\Text\TextValue;
use App\Domain\Crystallization\Values\Time\TimeValue;

/**
 * Termín (CONTEXT: Termín): s kým, zaměření nebo práce, odkdy dokdy (den s časem, nebo jen den)
 * a k čemu, jak to řemeslník řekl.
 *
 * Co hotovému bloku chybí, aby z něj šlo podržení (#1147; rozhodnutí manažera k #269), je otázka
 * po domluvení, nic se nedomýšlí: druh termínu, konec práce a konec, který není před začátkem.
 * Na konec zaměření se neptá, jeho délku doplní až návrh. Čte jen strukturované hodnoty slotů.
 *
 * Zakázku (`job`) vyplní jen kód po domluvení (#1163, {@see SentenceSlots::$codeFields}).
 *
 * TODO(#1164): návrh termínu (příkaz podržení): délku zaměření bez konce, zakázku, pracovníka
 * a nového člověka; do té doby hotový blok termínu návrh nemá.
 */
final readonly class AppointmentSentence extends RuledSentence
{
    public const string NAME = 'appointment';

    /** Chybí druh termínu (zakladatel k #269 přes manažera). */
    public const string KIND_QUESTION = 'Zaměření, nebo práce?';

    /** Práce bez konce (zakladatel k #269 přes manažera). */
    public const string END_QUESTION = 'Do kdy to mám blokovat?';

    /** Konec před začátkem (schválil orchestrátor k #1147). */
    public const string END_BEFORE_START_QUESTION = 'Konec mi vychází před začátkem. Do kdy to mám blokovat?';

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
        ], [], [...SharedSlots::WHO_LABEL, 'kind' => 'druh', 'time' => 'kdy', 'end' => 'dokdy', 'about' => 'k čemu', 'job' => 'zakázka'], [
            'job' => [JobValue::NAME, NewJobValue::NAME],
        ]);
    }

    public function blockQuestions(Block $block): array
    {
        $kind = $block->slot('kind')->value?->data['value'] ?? null;
        $start = self::when($block, 'time');
        $end = self::when($block, 'end');

        return array_values(array_filter([
            $kind === null ? new SlotQuestion('kind', self::KIND_QUESTION, array_map(
                fn (AppointmentKind $option) => new SlotValue(['kind' => AppointmentKindValue::NAME, 'value' => $option->value]),
                AppointmentKind::cases(),
            )) : null,
            match (true) {
                $start !== null && $end !== null && $end->isBefore($start) => new SlotQuestion('end', self::END_BEFORE_START_QUESTION),
                $kind === AppointmentKind::Work->value && $end === null => new SlotQuestion('end', self::END_QUESTION),
                default => null,
            },
        ]));
    }

    /** @return list<BlockProposal> */
    public function proposals(Block $block): array
    {
        return [];
    }

    protected function rules(): array
    {
        $when = [new UnreadableTimeRule, new NightTimeRule, new PastTimeRule];

        return ['time' => $when, 'end' => $when];
    }

    private static function when(Block $block, string $slot): ?AppointmentTime
    {
        $value = $block->slot($slot)->value;

        return $value === null ? null : AppointmentTime::of($value);
    }
}
