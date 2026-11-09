<?php

namespace App\Domain\Assistant\Sources\Subject;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;

/** Běžný tah: odpovídá na nezodpovězené vstupy svého subjektu. */
final readonly class SubjectSource implements TurnSource
{
    public function name(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return $subject->inputs($turn->subjectId, $channels, $turn->afterInputId, $turn->lastInputId, resume: true);
    }

    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return $subject->inputs($turn->subjectId, $channels, $turn->lastInputId);
    }

    public function checkFacts(AssistantTurn $turn): array
    {
        return [];
    }

    public function templateOnFallback(): bool
    {
        return true;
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
