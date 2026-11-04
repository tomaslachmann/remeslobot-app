<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome;

use App\Domain\Evals\EvalsServiceProvider;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Registry\Named;
use Closure;
use InvalidArgumentException;

/**
 * Kontrola koncového stavu běhu (klíč v `outcome`): modul v podsložce `Outcome/<Druh>`
 * registrovaný pod {@see EvalsServiceProvider::OUTCOMES}. Čte svět běhu (databázi firmy,
 * poslední zprávu), ne vnitřek tahu.
 */
interface OutcomeCheck extends Named
{
    /**
     * Ověří konfiguraci z případu (při načtení, před voláním modelu) a vrátí kontrolu, která
     * po běhu vrátí popis každé nesplněné podmínky.
     *
     * @return Closure(TurnWorld): list<string>
     *
     * @throws InvalidArgumentException když konfigurace nemá tvar
     */
    public function prepare(mixed $config): Closure;
}
