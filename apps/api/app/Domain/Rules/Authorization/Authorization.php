<?php

namespace App\Domain\Rules\Authorization;

/**
 * Jedno místo, kde dohody rozhodují o úkonu Báry (ADR 0051; zakladatel 27. 12. 2026: „dohody jsou autorizace pro báru
 * na všechny tooly atd“). Dostane popis úkonu a vrátí rozhodnutí; model se nevolá. Samo žádné pravidlo nemá: zeptá se
 * modulů druhů ({@see Judge}) a složí, co řekly. Provedení je nejpřísnější z nich ({@see Execution::stricterThan()}), informování nejhlasitější
 * ({@see Inform::louderThan()}; bez dohody o komunikaci se řemeslník o úkonu dozví); co platí, když o úkonu žádný druh nemluví, říká
 * {@see Decision::unvoiced()}.
 *
 * Nepatří sem tarif a kanál, pevné hranice a vůle zákazníka, třídy rizika, limity, plánování a fronta, životní cyklus
 * karet, doručení push ani texty (ADR 0051, „Co do `Authorization` nepatří“).
 */
final readonly class Authorization
{
    /** @param  iterable<Judge>  $judges */
    public function __construct(private iterable $judges) {}

    /** Čte ve firmě z `CompanyContext::run()` volajícího (RLS). */
    public function decide(Act $act): Decision
    {
        $execution = null;
        $inform = null;
        $reasons = [];
        foreach ($this->judges as $judge) {
            $judgement = $judge->judge($act);
            if ($judgement === null) {
                continue;
            }
            $says = $judgement->reason->says;
            $execution = $says !== null && ($execution === null || $says->stricterThan($execution)) ? $says : $execution;
            $informs = $judgement->inform;
            $inform = $informs !== null && ($inform === null || $informs->louderThan($inform)) ? $informs : $inform;
            $reasons = [...$reasons, $judgement->reason, ...$judgement->others];
        }

        return new Decision($execution ?? Decision::unvoiced($act)->execution, $inform ?? Inform::Alert, $reasons);
    }
}
