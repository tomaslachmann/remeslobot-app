<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Support\Tenancy\CompanyContext;

/**
 * Přestal tah platit? Jediné místo téhle kontroly: tah zrušil řemeslník (#924), znovu ho otevřel
 * konzument vrácení přiřazení, nebo subjekt ví, že ho skutečnost předběhla, i když konzument ještě
 * neběžel (#692). Zrušený tah končí `cancelled`, ostatní `done`.
 */
final readonly class TurnStop
{
    public function __construct(private TurnJournal $journal, private TurnSubjects $subjects) {}

    public function applies(AssistantTurn $turn): bool
    {
        return $this->state($turn) !== null;
    }

    /** Stav, kterým tah skončí, protože přestal platit; `null`, když platí dál. */
    public function state(AssistantTurn $turn): ?TurnState
    {
        return $this->cancelled($turn)
            ?? ($this->journal->reopened($turn) || CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)->overtaken($turn)) ? TurnState::Done : null);
    }

    /** Stav tahu, který zrušil řemeslník; `null`, když zrušený není. */
    public function cancelled(AssistantTurn $turn): ?TurnState
    {
        return $this->journal->cancelled($turn) ? TurnState::Cancelled : null;
    }
}
