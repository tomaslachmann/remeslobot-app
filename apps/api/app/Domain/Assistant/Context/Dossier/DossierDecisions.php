<?php

namespace App\Domain\Assistant\Context\Dossier;

use Carbon\CarbonImmutable;

/**
 * Dřívější rozhodnutí myslících tahů nad subjektem (CONTEXT: Rozhodnutí; `assistant_decisions`),
 * aby Bára viděla, co už rozhodla: že mlčí, protože čeká na zákazníka, nebo že se chtěla podívat
 * znovu. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-type Decision array{decided_at: CarbonImmutable, kind: string, reason: string, note: string|null, look_again_at: CarbonImmutable|null}
 */
interface DossierDecisions
{
    /**
     * Rozhodnutí nad subjektem pod kterýmkoli z `$subjectIds` (spojené místnosti) od `$since`, nejvýš
     * `$limit` nejnovějších, seřazená od nejstaršího.
     *
     * @param  list<string>  $subjectIds
     * @return list<Decision>
     */
    public function of(string $subjectType, array $subjectIds, CarbonImmutable $since, int $limit): array;
}
