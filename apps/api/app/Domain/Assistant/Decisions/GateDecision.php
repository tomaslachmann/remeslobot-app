<?php

namespace App\Domain\Assistant\Decisions;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Registry\Named;

/**
 * Co se stane s voláním nástroje podle rozhodnutí brány: proveď, proveď a oznam, navrhni, odmítni
 * (jména odpovídají `Actions\Risk\Verdict`).
 * Modul v podsložce `Decisions/<Rozhodnutí>` registrovaný pod
 * {@see AssistantServiceProvider::DECISIONS}; jméno je v kroku `gate_decision`, takže obnovený
 * tah najde modul podle uloženého jména. Jádro tahu se podle rozhodnutí nevětví.
 */
interface GateDecision extends Named
{
    /**
     * Provede rozhodnutí. Po pádu tahu se volá znovu se stejným klíčem (viz `TurnTool::run`).
     */
    public function apply(ToolCall $call, ToolRun $run, GateVerdict $verdict): ToolOutcome;

    /**
     * Spustí rozhodnutí nástroj? Do rady k počtu volání se nepočítá jen provedené volání nástroje na odpověď
     * ({@see TurnMode::answerTool()}): to hlídá nástroj sám; volání, ke kterému se nedostal, se počítá.
     */
    public function runsTool(): bool;
}
