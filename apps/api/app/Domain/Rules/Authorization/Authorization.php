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
 * 2. Moduly druhů ({@see Judge}) řeknou, co každá jejich dohoda znamená pro každý cíl; mezi dohodami nevybírají.
 * 3. Tady se hlasy složí:
 *    - cíl, pro který povolení získat nejde ({@see RuleTarget::$grantable}), povolení ani ztišení nedostane;
 *    - možný cíl ({@see RuleTarget::$possible}) smí jen zpřísnit, a jen dohodou na sobě samém: jeho zákaz a „zeptej
 *      se“ platí, jeho povolení ani ztišení se nepoužije a povolení odjinud ho nepřebije (invariant 2);
 *    - u téhož cíle platí přesnější dohoda a kde se dvě střetnou, Bára se zeptá ({@see Precision});
 *    - dohoda, která o úkonu nemluví jistě (téma odjinud, které určil model), ho smí jen zpřísnit, ledaže řemeslník
 *      ve střetu se „zeptej se“, které úkon drží, řekl „jednej sama“;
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
        return $this->decideAll([$act])[0];
    }

    /**
     * Rozhodnutí o úkonech `$acts` s týmiž cíli (přehled oblastí pro model): dohody i rozsahy cílů se čtou jednou.
     *
     * @param  non-empty-list<Act>  $acts
     * @return non-empty-list<Decision>
     */
    public function decideAll(array $acts): array
    {
        $rules = $this->rules->ranked();
        $withAgreement = array_map(fn (RuleInEffect $rule): EntityRef => new EntityRef((string) $rule->scopeType, (string) $rule->scopeId), $rules);
        $targets = $this->targets->ofAct($acts[0]->targets, $withAgreement);

        return array_map(fn (Act $act): Decision => $this->ruled(new Ruling($act, $targets, $rules)), $acts);
    }

    /**
     * Rozhodnutí o úkonu `$act` pro cíl `$target` nad dohodami `$rules`, které volající už načetl a cíl vyřešil: pro toho,
     * kdo zkouší víc úkonů nad dohodami, které teprve vznikají ({@see Crossings}).
     *
     * @param  list<RuleInEffect>  $rules  jako {@see RulesInEffect::ranked()}
     */
    public function over(Act $act, RuleTarget $target, array $rules): Decision
    {
        return $this->ruled(new Ruling($act, [$target], $rules));
    }

    private function ruled(Ruling $ruling): Decision
    {
        $act = $ruling->act;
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
        $strictest = fn (?Execution $says, Reason $reason): ?Execution => $reason->decides() !== null && ($says === null || $reason->decides()->stricterThan($says)) ? $reason->decides() : $says;
        $loudest = fn (?Inform $informs, Reason $reason): ?Inform => $reason->inform !== null && ! $reason->overruled && ($informs === null || $reason->inform->louderThan($informs)) ? $reason->inform : $informs;
        foreach ($ruling->targets as $target) {
            $own = array_filter($reasons, fn (Reason $reason): bool => $reason->target === $target);
            [$sure, $unsure] = [array_filter($own, fn (Reason $reason): bool => ! $reason->unsure), array_filter($own, fn (Reason $reason): bool => $reason->unsure)];
            $says = array_reduce($sure, $strictest);
            $informs = array_reduce($sure, $loudest);
            if (! $target->possible) {
                $says ??= $act->area === null ? Execution::Allow : Execution::RequireApproval;
                $informs ??= Inform::Alert;
            }
            // Dohoda, která o úkonu nemluví jistě, ho smí jen zpřísnit: bez jisté dohody platí výchozí stav, ne ona.
            $says = array_reduce($unsure, $strictest, $says);
            $informs = array_reduce($unsure, $loudest, $informs);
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
