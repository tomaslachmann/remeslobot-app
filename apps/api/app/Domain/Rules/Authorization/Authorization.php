<?php

namespace App\Domain\Rules\Authorization;

/**
 * Jedno místo, kde dohody rozhodují o úkonu Báry (ADR 0051; zakladatel 27. 12. 2026: „dohody jsou autorizace pro báru
 * na všechny tooly atd“). Dostane popis úkonu a vrátí rozhodnutí; model se nevolá. Samo žádné pravidlo nemá: zeptá se
 * modulů druhů ({@see Judge}) a složí, co řekly. Mezi druhy platí přesnější dohoda ({@see Precision}: rozsahem i oblastí
 * uvnitř druhé); kde žádná přesnější není, je provedení nejpřísnější z hlasů ({@see Execution::stricterThan()}).
 * Informování je nejhlasitější ({@see Inform::louderThan()}; bez dohody o komunikaci se řemeslník o úkonu dozví); co
 * platí, když o úkonu žádný druh nemluví, říká {@see Decision::unvoiced()}.
 *
 * Nepatří sem tarif a kanál, pevné hranice a vůle zákazníka, třídy rizika, limity, plánování a fronta, životní cyklus
 * karet, doručení push ani texty (ADR 0051, „Co do `Authorization` nepatří“).
 */
final readonly class Authorization
{
    /** @param  iterable<Judge>  $judges */
    public function __construct(private iterable $judges, private Precision $precision) {}

    /** Čte ve firmě z `CompanyContext::run()` volajícího (RLS). */
    public function decide(Act $act): Decision
    {
        $execution = null;
        $inform = null;
        $reasons = [];
        $judgements = [];
        foreach ($this->judges as $judge) {
            $judgements[] = $judge->judge($act);
        }
        foreach ($this->precision->settle($act, array_values(array_filter($judgements))) as $judgement) {
            $says = $judgement->reason->overruled ? null : $judgement->reason->says;
            $execution = $says !== null && ($execution === null || $says->stricterThan($execution)) ? $says : $execution;
            $informs = $judgement->inform;
            $inform = $informs !== null && ($inform === null || $informs->louderThan($inform)) ? $informs : $inform;
            $reasons = [...$reasons, $judgement->reason, ...$judgement->others];
        }

        return new Decision($execution ?? Decision::unvoiced($act)->execution, $inform ?? Inform::Alert, $reasons);
    }
}
