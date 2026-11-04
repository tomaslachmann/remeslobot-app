<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Slots\SlotQuestion;

/**
 * Otázky po domluvení (návrh §3.3–3.4): jedna na každý nejasný slot druhu věty bloku
 * ({@see Block::questions()}) a jedna na každou opravu, která jmenovala víc slotů (oprava mění
 * právě jeden slot, takže kód se zeptá, který). Sloty dřívějšího druhu věty se nepočítají.
 * Otázka je `{slots, question, options}`: u slotu jeho klíč, text a možnosti z otázky slotu,
 * u opravy jmenované sloty bez možností.
 */
final readonly class FinalQuestions
{
    /** Text otázky na opravu se dvěma sloty (moje volba; texty pravidel jsou v modulech #267). */
    public const string CORRECTION = 'Nevím, co z toho chceš opravit.';

    public function __construct(private SentenceKinds $kinds) {}

    /**
     * @param  list<list<string>>  $corrections  opravy diktátu, které jmenovaly víc slotů
     * @return list<array{slots: list<string>, question: string, options: list<array<string, mixed>>}>
     */
    public function of(Block $block, array $corrections): array
    {
        $kind = $block->sentenceKind;

        if ($kind === null) {
            return [];
        }
        $slots = $this->kinds->get($kind)->slots();
        $questions = array_map(fn (SlotQuestion $question) => self::slotQuestion($question->toArray()), $block->questions($slots));

        foreach ($corrections as $named) {
            $held = array_values(array_filter($named, $slots->holds(...)));

            if ($held !== []) {
                $questions[] = ['slots' => $held, 'question' => self::CORRECTION, 'options' => []];
            }
        }

        return $questions;
    }

    /**
     * @param  array{slot: string, question: string, options: list<array<string, mixed>>}  $question
     * @return array{slots: list<string>, question: string, options: list<array<string, mixed>>}
     */
    private static function slotQuestion(array $question): array
    {
        return ['slots' => [$question['slot']], 'question' => $question['question'], 'options' => $question['options']];
    }
}
