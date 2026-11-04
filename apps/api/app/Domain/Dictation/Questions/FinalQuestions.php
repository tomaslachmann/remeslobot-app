<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\SentenceSlots;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Dictation\Corrections\OpenCorrection;

/**
 * Otázky po domluvení (návrh §3.3–3.4): jedna na každý nejasný slot druhu věty bloku
 * ({@see Block::questions()}) a jedna na každou otevřenou opravu se dvěma a více sloty
 * ({@see OpenCorrection}). Sloty dřívějšího druhu věty se nepočítají. Otázka je
 * `{slots, question, options}`: u slotu jeho klíč, text a možnosti z otázky slotu, u opravy
 * jmenované sloty, v textu citace řečeného úseku a jména slotů, jako možnosti sloty s navrženou
 * hodnotou.
 */
final readonly class FinalQuestions
{
    /**
     * Text otázky na opravu se dvěma sloty (zakladatel 4. 11. 2026): sloveso v rodu persony,
     * citace řečeného úseku a jména jmenovaných slotů ({@see SentenceSlots::label()}) jako volba.
     */
    public const string CORRECTION = '%s jsem „%s“, ale nevím, čeho se to týká. Mám změnit %s?';

    /** Spojka poslední možnosti volby: „komu, nebo k čemu“, „komu, kdy, nebo k čemu“. */
    public const string OR = ', nebo ';

    /** Sloveso otázky na opravu podle rodu persony: ženský, mužský. */
    public const array HEARD = ['Slyšela', 'Slyšel'];

    public function __construct(private SentenceKinds $kinds, private AssistantPersonas $personas) {}

    /**
     * @param  list<OpenCorrection>  $corrections  otevřené opravy diktátu
     * @return list<array{slots: list<string>, question: string, options: list<array<string, mixed>>}>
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

        foreach ($corrections as $correction) {
            $held = array_values(array_filter($correction->options, fn (array $option) => $slots->holds($option['slot'])));

            if ($held !== []) {
                $questions[] = [
                    'slots' => array_column($held, 'slot'),
                    'question' => sprintf(self::CORRECTION, $heard, $correction->quote, self::choice($slots, $held)),
                    'options' => $held,
                ];
            }
        }

        return $questions;
    }

    /**
     * Jména slotů možností jako volba: „komu“, „komu, nebo k čemu“, „komu, kdy, nebo k čemu“.
     *
     * @param  non-empty-list<array{slot: string, value: array<string, mixed>|null}>  $options
     */
    private static function choice(SentenceSlots $slots, array $options): string
    {
        $labels = array_map(fn (array $option) => (string) $slots->label($option['slot']), $options);
        $last = array_pop($labels);

        return $labels === [] ? $last : implode(', ', $labels).self::OR.$last;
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
