<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Gate\RiskClass\RiskClassStep;

/**
 * Nástroj, jehož riziko kromě statického typu ({@see TurnTool::riskType()}) určuje i modul, který volání vybere
 * (#227): šablona zprávy podle `template_id` nese oblast samostatnosti a s ní třídu rizika. Brána rozhodne každý
 * typ a platí nejpřísnější ({@see RiskClassStep}). Typ dává modul z registru kódu, ne text ani jiný argument modelu
 * (ADR 0041, zakladatel 5. 11. 2026: „Zařazení se proto bere z modulu šablony“); model jen vybírá, který modul.
 */
interface CallRiskTypes extends TurnTool
{
    /**
     * Typy se značkou třídy rizika, které volání `$call` přidává ke statickému typu nástroje; prázdný seznam = jen
     * statický typ (neutrální šablona, neznámé `template_id`, které nástroj stejně odmítne).
     *
     * @return list<class-string>
     */
    public function callRiskTypes(ToolCall $call): array;
}
