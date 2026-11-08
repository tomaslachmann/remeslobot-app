<?php

namespace App\Domain\Assistant\Sources\Dictation;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Dictation\Passes\DictationPasses;

/** Tah diktátu: smyčkou tahu nejde (vstupy má ve vlastních průchodech), bránou ale ano a nic mu neomezuje. */
final readonly class DictationSource implements TurnSource
{
    public function name(): string
    {
        return DictationPasses::SUBJECT;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return new TurnInputs([], null);
    }

    public function checkFacts(AssistantTurn $turn): array
    {
        return [];
    }

    public function templateOnFallback(): bool
    {
        return false;
    }

    public function refusal(TurnTool $tool): ?string
    {
        return null;
    }

    public function followsUp(): bool
    {
        return false;
    }
}
