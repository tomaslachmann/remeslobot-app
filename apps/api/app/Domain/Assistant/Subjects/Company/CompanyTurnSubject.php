<?php

namespace App\Domain\Assistant\Subjects\Company;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\AddressedProposals;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Firma jako subjekt porady (CONTEXT: Porada; ADR 0044, #263). Vstupy dává zdroj podnětů, co Bára o firmě ví,
 * nese její složka (`CompanyDossier`). Firma rozhovor nemá: otázka a oznámení z porady jdou do rozhovoru
 * nejstaršího vlastníka ({@see AddressedProposals}).
 */
final readonly class CompanyTurnSubject implements AddressedProposals, ExistingSubject, TurnSubject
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

    /** Porada mluví do rozhovoru řemeslníka. */
    public function proposalSubject(): string
    {
        return ConversationSubject::NAME;
    }

    /** Firma bez aktivního vlastníka nemá komu psát; vzniknout nemá (firmu zakládá její vlastník). */
    public function proposalSubjectId(AssistantTurn $turn): string
    {
        return CompanyContext::run($turn->companyId, fn () => Membership::eldestOwner($turn->companyId))
            ?? throw new LogicException("Firma {$turn->companyId} nemá aktivního vlastníka, porada nemá komu psát.");
    }
}
