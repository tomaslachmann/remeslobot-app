<?php

namespace App\Domain\Dictation\Answers\Correction;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Domain\Dictation\Answers\AnsweredSlot;
use App\Domain\Dictation\Answers\QuestionAnswer;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Questions\CorrectionQuestion;

/**
 * Odpověď na otázku na nejasnou opravu ({@see CorrectionQuestion}): slot, který se má podle opravy
 * změnit, nebo `null` = nic neměnit. Hodnotu vezme z návrhu u opravy (`dictations.corrections`),
 * klient ji neposílá. Oprava se po odpovědi zavře; otázka se s ní páruje podle úseku a slotů.
 * Slot, ke kterému oprava hodnotu nenavrhla, odpověď nezmění (`no_proposed_value`).
 *
 * @phpstan-import-type Question from QuestionAnswer
 */
final readonly class CorrectionAnswer implements QuestionAnswer
{
    public function answers(array $question): bool
    {
        return $question['correction'] !== null;
    }

    public function apply(array $question, ?string $slot, ?array $value, Block $block, array $corrections, SentenceKind $kind, ValueContext $context): array
    {
        $index = self::paired($question, $corrections);

        if ($index === null || $value !== null || ($slot !== null && ! in_array($slot, $question['slots'], true))) {
            throw new Rejection('answer_not_offered', 'Tahle odpověď mezi možnostmi není.');
        }
        $rest = array_values(array_diff_key($corrections, [$index => true]));

        if ($slot === null) {
            return [$block, $rest];
        }
        $option = array_column($corrections[$index]->options, null, 'slot')[$slot] ?? null;

        if ($option === null || ($option['value'] === null && ! $option['cleared'])) {
            throw new Rejection('no_proposed_value', 'K téhle opravě nevím, na co to změnit.');
        }
        $proposed = $option['value'] === null ? null : new SlotValue($option['value']);

        return [$block->with(AnsweredSlot::settle($block->slot($slot)->corrected($proposed), $kind, $context, null)), $rest];
    }

    /**
     * Otevřená oprava otázky: stejný úsek a sloty otázky jsou mezi jejími sloty.
     *
     * @param  Question  $question
     * @param  list<OpenCorrection>  $corrections
     */
    private static function paired(array $question, array $corrections): ?int
    {
        $range = $question['correction'];

        foreach ($corrections as $index => $correction) {
            if ($range !== null && $correction->segmentId === $range['segment_id'] && $correction->from === $range['from'] && $correction->to === $range['to']
                && array_diff($question['slots'], $correction->slots) === []) {
                return $index;
            }
        }

        return null;
    }
}
