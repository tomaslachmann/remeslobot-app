<?php

namespace App\Domain\Dictation\Questions;

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\CheckedSentence;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Dictation\Answers\QuestionAnswers;
use App\Domain\Dictation\Dictations;

/**
 * Hotový blok po kontrole druhu věty proti datům firmy ({@see CheckedSentence}), než se z něj
 * složí otázky po domluvení ({@see FinalQuestions}): po finálním průchodu ({@see Dictations::finish()})
 * i po každé odpovědi ({@see QuestionAnswers}). Druh bez kontroly blok vrátí, jak je; jádro se podle
 * druhu nevětví. Čte ve firmě z kontextu.
 */
final readonly class BlockCheck
{
    public function __construct(private SentenceKinds $kinds) {}

    public function of(Block $block): Block
    {
        $kind = $block->sentenceKind === null ? null : $this->kinds->get($block->sentenceKind);

        return $kind instanceof CheckedSentence ? $kind->checked($block) : $block;
    }
}
