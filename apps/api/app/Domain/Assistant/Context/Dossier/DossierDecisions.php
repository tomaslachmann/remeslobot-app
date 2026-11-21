<?php

namespace App\Domain\Assistant\Context\Dossier;

use Carbon\CarbonImmutable;

/**
 * Dřívější rozhodnutí myslících tahů nad subjektem (CONTEXT: Rozhodnutí; `assistant_decisions`),
 * aby Bára viděla, co už rozhodla: že mlčí, protože čeká na zákazníka, nebo že se chtěla podívat
 * znovu. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-type Decision array{decided_at: CarbonImmutable, kind: string, reason: string, note: string|null, look_again_at: CarbonImmutable|null}
 * @phpstan-type SubjectDecision array{subject_type: string, subject_id: string, decision: Decision}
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

    /**
     * Rozhodnutí nad jakýmkoli subjektem kromě `$exceptType` od chvíle, kdy naposledy rozhodl tah nad subjektem
     * `$exceptType` (u firmy: od poslední porady, každá porada končí právě jedním rozhodnutím), nejdál do `$now`
     * (začátek tahu, ať obnovený tah dostane totéž); bez takového
     * rozhodnutí od `$fallbackSince`. Jen mlčení a „podívám se znovu“. Nejvýš `$limit` nejstarších.
     *
     * @return list<SubjectDecision>
     */
    public function sinceLast(string $exceptType, CarbonImmutable $now, CarbonImmutable $fallbackSince, int $limit): array;
}
