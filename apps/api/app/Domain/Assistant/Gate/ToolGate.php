<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecision;

/**
 * Brána nástrojů (CONTEXT: Brána nástrojů; ADR 0041): každé volání nástroje převede na jedno
 * rozhodnutí ({@see GateDecision}: proveď, proveď a oznam, navrhni, odmítni). Rozhodnutí se uloží
 * jako krok tahu dřív, než se podle něj jedná, a po obnově tahu se bere z kroku, brána znovu
 * nerozhoduje. Rozhodnutí, podle kterého se nástroj provede, nastaví strop verdiktu s rozsahem
 * zákazníka ({@see GateVerdict::$ceiling}, #344), který vynutí `Actions::run`. Tabulku třída ×
 * režim × samostatnost × scénář přinese #345; do té doby je vázaná {@see RiskClass\RiskClassGate}
 * (režim, pak třída rizika typu nástroje).
 */
interface ToolGate
{
    public function decide(ToolCall $call, AssistantTurn $turn): GateVerdict;

    /**
     * Odmítnutí volání, které jádro tahu nepustí bez ohledu na tabulku (strop volání nástrojů,
     * druhé volání v jedné odpovědi režimu bez paralelních volání). `$reason` je instruktivní
     * text pro model.
     */
    public function refuse(ToolCall $call, string $reason): GateVerdict;
}
