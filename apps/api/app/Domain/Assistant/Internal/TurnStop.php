<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Support\Tenancy\CompanyContext;

/**
 * Přestal tah platit? Jediné místo téhle kontroly: tah buď znovu otevřel konzument vrácení přiřazení,
 * nebo subjekt ví, že ho skutečnost předběhla, i když konzument ještě neběžel (#692).
 */
final readonly class TurnStop
{
    public function __construct(private TurnJournal $journal, private TurnSubjects $subjects) {}

    public function applies(AssistantTurn $turn): bool
    {
        return $this->journal->reopened($turn)
            || CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)->overtaken($turn));
    }
}
