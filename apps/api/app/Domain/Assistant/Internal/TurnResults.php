<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;

/**
 * Výsledky příkazů, které v tahu provedla volání jednoho nástroje bez chyby: ze záznamu příkazu, ne ze slov modelu.
 * Jediné místo, kde se skládají (#1210, review #1266 kolo 2, L2): podklady kontroly odpovědi (`CheckFacts`, {@see
 * \App\Domain\Assistant\Tools\ReachDetails}) a nástroje, které potřebují vědět, co tah už provedl.
 */
final readonly class TurnResults
{
    public function __construct(private TurnJournal $journal, private Actions $actions) {}

    /**
     * Výsledky příkazů volání nástroje `$toolName` v tahu `$turn`, od nejstaršího. S `$steps` z kroků, které volající
     * už načetl.
     *
     * @return list<Result>
     */
    public function of(AssistantTurn $turn, string $toolName, ?TurnSteps $steps = null): array
    {
        $results = array_map(fn (string $id) => $this->at($turn, $id), ($steps ?? $this->journal->steps($turn))->invocations($toolName));

        return array_values(array_filter($results, fn (?Result $result) => $result !== null));
    }

    /** Výsledek příkazu jednoho volání, podle jeho záznamu `$invocationId`. */
    public function at(AssistantTurn $turn, string $invocationId): ?Result
    {
        return $this->actions->outcomeOf(Actor::assistant($turn->companyId), $invocationId);
    }
}
