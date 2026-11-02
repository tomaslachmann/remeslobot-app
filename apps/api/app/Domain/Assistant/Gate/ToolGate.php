<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecision;

/**
 * Brána nástrojů (CONTEXT: Brána nástrojů; ADR 0041): každé volání nástroje převede na jedno
 * rozhodnutí ({@see GateDecision}: proveď, odmítni, od #104 i udělej návrh). Rozhodnutí se uloží
 * jako krok tahu dřív, než se podle něj jedná, a po obnově tahu se bere z kroku, brána znovu
 * nerozhoduje. Tabulku třída × režim × samostatnost × scénář přinese #104; do té doby je vázaná
 * {@see ModeAllowlist\ModeAllowlistGate}.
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
