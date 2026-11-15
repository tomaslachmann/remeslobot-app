<?php

namespace App\Domain\Assistant\Subjects\Company;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use LogicException;

/**
 * Kostra subjektu porady: job nad firmou zatím doběhne bez tahu a bez volání modelu.
 *
 * TODO(#263): složka a chování porady. Skutečný myslící tah a převzetí podnětů zapojí #224.
 */
final readonly class CompanyTurnSubject implements ExistingSubject, TurnSubject
{
    public function name(): string
    {
        return CueSubject::COMPANY;
    }

    /** Subjektem porady je firma sama. */
    public function existsInCompany(string $subjectId): bool
    {
        return $subjectId === Company::current()->id;
    }

    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs
    {
        return new TurnInputs([], null);
    }

    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        return '';
    }

    /** Nic, co by tah předběhlo, tu nevzniká. */
    public function overtaken(AssistantTurn $turn): bool
    {
        return false;
    }

    public function proposalSubject(): string
    {
        throw new LogicException('Porada zatím nevytváří návrhy.');
    }
}
