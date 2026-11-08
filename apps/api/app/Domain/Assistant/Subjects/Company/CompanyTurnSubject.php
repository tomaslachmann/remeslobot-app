<?php

namespace App\Domain\Assistant\Subjects\Company;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Events\CueSubject;
use LogicException;

/** Kostra subjektu porady. Složku a chování porady dodá #263. */
final readonly class CompanyTurnSubject implements TurnSubject
{
    public function name(): string
    {
        return CueSubject::COMPANY;
    }

    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs
    {
        return new TurnInputs([], null);
    }

    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        return '';
    }

    public function proposalSubject(): string
    {
        throw new LogicException('Porada zatím nevytváří návrhy.');
    }
}
