<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Job\JobScopeType;

/**
 * Zakázky, kterých se může týkat úkon s nejistým rozsahem ({@see Act::$scopeCertain}; ADR 0051, invariant 2): otevřené
 * zakázky jeho zákazníka, na kterých platí dohoda daného druhu. Druh se pak zeptá i na ně a přísnější dohoda některé
 * z nich úkon podrží; povolení užšího rozsahu se nepoužije. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 */
final readonly class PossibleJobs
{
    public function __construct(private RulesInEffect $rules) {}

    /**
     * @return list<string> ID zakázek; prázdné u úkonu s jistým rozsahem, bez zákazníka a když druh na žádné zakázce
     *                      dohodu nemá (zakázky se pak nečtou)
     */
    public function of(Act $act, string $kind): array
    {
        if ($act->scopeCertain || $act->jobId !== null || $act->customerId === null) {
            return [];
        }
        $withAgreement = $this->rules->scopesWith($kind, JobScopeType::NAME);

        return $withAgreement === [] ? [] : JobCustomer::openAmong($withAgreement, PersonMerge::currentId($act->customerId));
    }
}
