<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Dictation\Corrections\OpenCorrection;

/**
 * Otázky po domluvení (návrh §3.3–3.4): jedna na každý nejasný slot druhu věty bloku
 * ({@see Block::questions()}) a jedna na každou otevřenou opravu se dvěma a více sloty
 * ({@see OpenCorrection}). Sloty dřívějšího druhu věty se nepočítají. Otázka je
 * `{slots, question, options, correction}`: u slotu jeho klíč, text a možnosti z otázky slotu
 * a `correction` `null`, u opravy podle {@see CorrectionQuestion}.
 */
final readonly class FinalQuestions
{
    /** Sloveso otázky na opravu podle rodu persony: ženský, mužský. */
    public const array HEARD = ['Slyšela', 'Slyšel'];

    public function __construct(private SentenceKinds $kinds, private AssistantPersonas $personas, private CorrectionQuestion $correction) {}

    /**
     * @param  list<OpenCorrection>  $corrections  otevřené opravy diktátu
     * @return list<array{slots: list<string>, question: string, options: list<array<string, mixed>>, correction: array{segment_id: string, from: int, to: int}|null}>
     */
    public function of(string $companyId, Block $block, array $corrections): array
    {
        $kind = $block->sentenceKind;

        if ($kind === null) {
            return [];
        }
        $slots = $this->kinds->get($kind)->slots();
        $questions = array_map(fn (SlotQuestion $question) => self::slotQuestion($question->toArray()), $block->questions($slots));
        $heard = $this->personas->of($companyId)->gender->pick(...self::HEARD);

        $asked = array_map(fn (OpenCorrection $correction) => $this->correction->of($heard, $correction, $slots, $block), $corrections);

        return [...$questions, ...array_values(array_filter($asked))];
    }

    /**
     * @param  array{slot: string, question: string, options: list<array<string, mixed>>}  $question
     * @return array{slots: list<string>, question: string, options: list<array<string, mixed>>, correction: null}
     */
    private static function slotQuestion(array $question): array
    {
        return ['slots' => [$question['slot']], 'question' => $question['question'], 'options' => $question['options'], 'correction' => null];
    }
}
