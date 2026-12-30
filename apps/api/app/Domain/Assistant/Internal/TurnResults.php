<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;

/**
 * Výsledky příkazů, které v tahu provedla volání jednoho nástroje bez chyby: ze záznamu příkazu, ne ze slov modelu.
 * Jediné místo, kde se skládají (#1210, review #1266 kolo 2, L2): pro nástroje, které potřebují vědět, co tah už provedl.
 */
final readonly class TurnResults
{
    public function __construct(private TurnJournal $journal, private Actions $actions) {}

    /**
     * Výsledky příkazů volání nástroje `$toolName` v tahu `$turn`, od nejstaršího.
     *
     * @return list<Result>
     */
    public function of(AssistantTurn $turn, string $toolName): array
    {
        $actor = Actor::assistant($turn->companyId);
        $results = array_map(fn (string $id) => $this->actions->outcomeOf($actor, $id), $this->journal->steps($turn)->invocations($toolName));

        return array_values(array_filter($results, fn (?Result $result) => $result !== null));
    }
}
