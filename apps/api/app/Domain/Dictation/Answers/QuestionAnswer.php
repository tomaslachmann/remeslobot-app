<?php

namespace App\Domain\Dictation\Answers;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKind;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Questions\FinalQuestions;

/**
 * Odpověď na jeden druh otázky po domluvení ({@see FinalQuestions}): otázku nejasného slotu, nebo
 * otázku na nejasnou opravu. Modul pozná svou otázku a odpověď převede na blok a otevřené opravy;
 * {@see QuestionAnswers} se podle druhu otázky nevětví.
 *
 * @phpstan-type Question array{slots: list<string>, question: string, options: list<array<string, mixed>>, correction: array{segment_id: string, from: int, to: int}|null}
 */
interface QuestionAnswer
{
    /** @param  Question  $question */
    public function answers(array $question): bool;

    /**
     * Blok a otevřené opravy po odpovědi: `$slot` je slot, kterého se odpověď týká (`null` u opravy
     * = nic neměnit), `$value` hodnota slotu (jen u otázky slotu).
     *
     * @param  Question  $question
     * @param  array<string, mixed>|null  $value
     * @param  list<OpenCorrection>  $corrections
     * @return array{Block, list<OpenCorrection>}
     *
     * @throws Rejection `invalid_answer`, `answer_not_offered`, `no_proposed_value`
     */
    public function apply(array $question, ?string $slot, ?array $value, Block $block, array $corrections, SentenceKind $kind, ValueContext $context): array;
}
