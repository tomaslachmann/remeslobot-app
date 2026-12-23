<?php

namespace App\Domain\Push\Categories\Question;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Proposals\Types\WarnsTradesman;
use App\Domain\Push\Categories\PushCategory;

/**
 * Otázka: věta z obsahu otázky (znění, které řekne obsah), akce jsou nabídnuté možnosti odpovědi (nejvýš
 * tři, víc se vejde jen v aplikaci); odpověď vlastními slovy je v aplikaci.
 */
final readonly class QuestionPush implements PushCategory
{
    private const int MAX_ACTIONS = 3;

    public function __construct(private ProposalTypes $types) {}

    public function name(): string
    {
        return QuestionType::NAME;
    }

    public function text(OpenProposal $open): string
    {
        $type = $this->types->get($open->proposal->type);
        $text = ($type instanceof WarnsTradesman ? $type->warnedQuestion($open->proposal->payload) : null)
            ?? ($type instanceof SpokenAnswerType ? $type->spokenQuestion($open->proposal) : null)
            ?? ($type instanceof RelayedAnswerType ? $type->plainQuestion($open->proposal) : null);

        return $text !== null && $text !== '' ? $text : 'Čeká na tebe otázka.';
    }

    public function actions(OpenProposal $open): array
    {
        $actions = [];
        foreach ($open->options->choices as $choice) {
            if (is_string($choice['option'] ?? null)) {
                $actions[] = ['id' => 'option:'.count($actions), 'title' => $this->words($open->proposal, $choice['option'])];
            }
        }

        return array_slice($actions, 0, self::MAX_ACTIONS);
    }

    /** Možnost slovy obsahu ({@see SpokenAnswerType::spokenAnswer()}), ať na zamčené obrazovce nestojí její kód. */
    private function words(Proposal $proposal, string $option): string
    {
        $type = $this->types->get($proposal->type);
        $answered = $proposal->replicate();
        $answered->answer = ['option' => $option];

        return ($type instanceof SpokenAnswerType ? $type->spokenAnswer($answered) : null) ?? $option;
    }
}
