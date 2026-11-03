<?php

namespace App\Domain\Actions\Risk;

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Support\Registry\Named;
use Closure;

/**
 * Třída rizika (CONTEXT: Třída rizika; ADR 0041): co s akcí udělá parťák, zákazník a uživatel.
 * Je to statická deklarace na typu akce (nebo čtecího nástroje), nikdy argument modelu: typ
 * implementuje značku třídy ({@see markers()}). Modul v podsložce `Risk/<Třída>` registrovaný
 * pod {@see ActionsServiceProvider::RISK_CLASSES}; jádro se podle třídy nevětví.
 *
 * Zakladatel (3. 11. 2026): „náš produkt je autonomie, nesmíme asistentovi uříznout ruce, spíš
 * jen se zeptat vždy dokud nemá důvěru a nastavený dobrý a pevný ruleset“.
 */
interface RiskClass extends Named
{
    /**
     * Rozhraní, kterými typ třídu deklaruje (značka třídy, případně odvození z typu, třeba
     * `RequiresSignature`).
     *
     * @return list<class-string>
     */
    public function markers(): array;

    /**
     * Rozhodnutí pro aktéra.
     *
     * @param  Closure(): bool  $granted  povolil řemeslník parťákovi oblast akce (samostatnost #58,
     *                                    privilegia #194)? Modul se ptá, jen když na tom záleží.
     */
    public function decide(Actor $actor, Closure $granted): RiskDecision;
}
