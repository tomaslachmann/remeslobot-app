<?php

namespace App\Domain\Assistant\Sources\Subject;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\SubjectTradesmanWords;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;

/** Běžný tah: odpovídá na nezodpovězené vstupy svého subjektu. */
final readonly class SubjectSource implements TurnSource
{
    public function __construct(private SubjectTradesmanWords $words) {}

    public function name(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return $subject->inputs($turn->subjectId, $channels, $turn->afterInputId, $turn->lastInput(), resume: true);
    }

    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return $subject->inputs($turn->subjectId, $channels, $turn->lastInput());
    }

    /** Slova řemeslníka z karet subjektu, na které odpověděl (#1989): Bára je smí zákazníkovi kdykoli zopakovat. */
    public function checkFacts(AssistantTurn $turn): array
    {
        return $this->words->of($turn);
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
