<?php

namespace App\Domain\Rules\Authorization;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;

/**
 * Jedno místo, kde dohody rozhodují o úkonu Báry (ADR 0051; zakladatel 27. 12. 2026: „dohody jsou autorizace pro báru
 * na všechny tooly atd“). Dostane popis úkonu a vrátí rozhodnutí; model se nevolá. O druzích dohod ani o typech entit
 * neví nic. Tři kroky:
 *
 * 1. Rozsah se vyřeší jednou: z cílů úkonu jsou cíle dohod ({@see RuleTargets::ofAct()}) a platné dohody firmy se
 *    načtou jedním dotazem ({@see Ruling}).
 * 2. Moduly druhů ({@see Judge}) řeknou, co jejich dohoda znamená pro každý cíl.
 * 3. Tady se hlasy složí:
 *    - cíl, pro který povolení získat nejde ({@see RuleTarget::$grantable}), povolení ani ztišení nedostane;
 *    - možný cíl ({@see RuleTarget::$possible}) smí jen zpřísnit, a jen dohodou na sobě samém: jeho zákaz a „zeptej
 *      se“ platí, jeho povolení ani ztišení se nepoužije a povolení odjinud ho nepřebije (invariant 2);
 *    - u téhož cíle platí přesnější dohoda ({@see Precision});
 *    - úkon, který člen pustil jako výjimku ({@see Consent::MemberException}), zákaz z dohody nedrží;
 *    - mezi cíli platí přísnější provedení ({@see Execution::stricterThan()}) a hlasitější informování
 *      ({@see Inform::louderThan()}). Cíl, o kterém žádná dohoda nemluví, se chová jako bez dohody: úkon s oblastí se
 *      ptá, úkon bez oblasti (odpověď zákazníkovi) smí proběhnout, a řemeslník se o něm dozví.
 *
 * Nepatří sem tarif a kanál, pevné hranice a vůle zákazníka, třídy rizika, limity, plánování a fronta, životní cyklus
 * karet, doručení push ani texty (ADR 0051, „Co do `Authorization` nepatří“).
 */
final readonly class Authorization
{
    /** @param  iterable<Judge>  $judges */
    public function __construct(private iterable $judges, private RulesInEffect $rules, private RuleTargets $targets, private Precision $precision) {}

    /** Čte ve firmě z `CompanyContext::run()` volajícího (RLS). */
    public function decide(Act $act): Decision
    {
        $rules = $this->rules->ranked();
        $withAgreement = array_map(fn (RuleInEffect $rule): EntityRef => new EntityRef((string) $rule->scopeType, (string) $rule->scopeId), $rules);
        $ruling = new Ruling($act, $this->targets->ofAct($act->targets, $withAgreement), $rules);
        $reasons = [];
        foreach ($this->judges as $judge) {
            $reasons = [...$reasons, ...array_filter(array_map(self::admitted(...), $judge->judge($ruling)))];
        }
        $reasons = $this->precision->settle($act, $reasons);
        if ($act->consent === Consent::MemberException) {
            $reasons = array_map(fn (Reason $reason): Reason => $reason->says === Execution::Deny ? $reason->overruled() : $reason, $reasons);
        }
        $execution = null;
        $inform = null;
        foreach ($ruling->targets as $target) {
            $own = array_filter($reasons, fn (Reason $reason): bool => $reason->target === $target);
            $says = array_reduce($own, fn (?Execution $strictest, Reason $reason): ?Execution => $reason->says !== null && ! $reason->overruled && ($strictest === null || $reason->says->stricterThan($strictest)) ? $reason->says : $strictest);
            $informs = array_reduce($own, fn (?Inform $loudest, Reason $reason): ?Inform => $reason->inform !== null && ($loudest === null || $reason->inform->louderThan($loudest)) ? $reason->inform : $loudest);
            if (! $target->possible) {
                $says ??= $act->area === null ? Execution::Allow : Execution::RequireApproval;
                $informs ??= Inform::Alert;
            }
            $execution = $says !== null && ($execution === null || $says->stricterThan($execution)) ? $says : $execution;
            $inform = $informs !== null && ($inform === null || $informs->louderThan($inform)) ? $informs : $inform;
        }

        return new Decision($execution ?? Execution::RequireApproval, $inform ?? Inform::Alert, $reasons);
    }

    /** Hlas, jak se pro svůj cíl smí počítat; `null`, když se nepočítá vůbec. */
    private static function admitted(Reason $reason): ?Reason
    {
        $target = $reason->target;
        if ($target->possible) {
            $onItself = $reason->rule->scopeType === $target->target->entity->type && $reason->rule->scopeId === $target->target->entity->id;

            return $onItself && $reason->says?->stricterThan(Execution::Allow) === true ? new Reason($reason->says, $reason->rule, $target) : null;
        }
        if ($target->grantable) {
            return $reason;
        }

        return $reason->says?->stricterThan(Execution::Allow) === true ? new Reason($reason->says, $reason->rule, $target) : null;
    }
}
