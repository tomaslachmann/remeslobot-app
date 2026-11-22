<?php

namespace App\Domain\Assistant\Sources;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_WORDS} z odpovědi řemeslníka na kartu (#731, #1281): co řekl (`said`),
 * celá jeho zpráva z rozhovoru (`message`) a otázka, na kterou odpovídal (`question`, znění pro člověka bez pokynů pro
 * Báru, #1235); „Ano“ samo nic neříká. Jedno složení pro každý zdroj tahu, který slova řemeslníka předává zákazníkovi:
 * navazující tah v rozhovoru i myslící tah po odpovědi na svou kartu. Kterou kartu tah předává, ví zdroj.
 */
final readonly class TradesmanWords
{
    public function __construct(private ProposalTypes $types) {}

    /**
     * Podklad z odpovědi na kartu `$proposal`; `null`, když karta slova řemeslníka nenese (nezodpovězená, zmizela).
     *
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    public function of(?Proposal $proposal): ?array
    {
        $said = $proposal?->answerWords();
        if ($proposal === null || $said === null) {
            return null;
        }
        $message = $proposal->answerMessage();
        $question = $this->plainQuestion($proposal);

        return ['kind' => ClaimCheck::TRADESMAN_WORDS, 'content' => ['said' => $said, ...($message === null ? [] : ['message' => $message]), ...($question === null ? [] : ['question' => $question])]];
    }

    /** Na co se Bára ptala, jak to říká obsah karty ({@see RelayedAnswerType::plainQuestion()}); předání svou otázku nemá. */
    private function plainQuestion(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof RelayedAnswerType ? $type->plainQuestion($proposal) : null;
    }
}
