<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Support\Tenancy\CompanyContext;

/**
 * Přestal tah platit? Jediné místo téhle kontroly: tah zrušil řemeslník (#924), znovu ho otevřel
 * konzument vrácení přiřazení, nebo subjekt ví, že ho skutečnost předběhla, i když konzument ještě
 * neběžel (#692). Zrušený tah končí `cancelled`, ostatní `done` ({@see ends()}).
 */
final readonly class TurnStop
{
    public function __construct(private TurnJournal $journal, private TurnSubjects $subjects) {}

    public function applies(AssistantTurn $turn): bool
    {
        return $this->state($turn) !== null;
    }

    /** Stav, kterým tah skončí, protože přestal platit; `null`, když platí dál. */
    private function state(AssistantTurn $turn): ?TurnState
    {
        return $this->cancelled($turn)
            ?? ($this->journal->reopened($turn) || CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)->overtaken($turn)) ? TurnState::Done : null);
    }

    /** Stav tahu, který zrušil řemeslník; `null`, když zrušený není. */
    private function cancelled(AssistantTurn $turn): ?TurnState
    {
        return $this->journal->cancelled($turn) ? TurnState::Cancelled : null;
    }

    /**
     * Tah přestal platit ({@see state()}): skončí bez odpovědi i bez předání stavem, který řekl
     * {@see state()}, a vrátí `true`; když platí, běží dál (`false`). Znovu ho otevře konzument vrácení
     * přiřazení, až zavře karty, ať nový tah nad tím, co v místnosti zbylo, kartu z cizích zpráv nevidí
     * a odpověď, která mezitím odešla, se neopakuje.
     *
     * @phpstan-impure
     */
    public function ends(AssistantTurn $turn): bool
    {
        return $this->endsAs($turn, $this->state($turn));
    }

    /**
     * Totéž jen pro tah, který zrušil řemeslník ({@see cancelled()}): před dalším voláním modelu.
     *
     * @phpstan-impure
     */
    public function endsCancelled(AssistantTurn $turn): bool
    {
        return $this->endsAs($turn, $this->cancelled($turn));
    }

    /**
     * Tah skončí stavem `$state`; bez stavu běží dál.
     *
     * @phpstan-impure
     */
    private function endsAs(AssistantTurn $turn, ?TurnState $state): bool
    {
        if ($state === null) {
            return false;
        }
        $this->journal->finish($turn, $state);

        return true;
    }
}
