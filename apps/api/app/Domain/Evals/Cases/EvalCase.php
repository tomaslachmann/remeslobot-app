<?php

namespace App\Domain\Evals\Cases;

use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;

/**
 * Jeden případ eval sady, ověřený při načtení ({@see CaseKind::parse()}). Běh je opakovatelný:
 * každý začíná od čistého stavu (případ nad databází si pokaždé založí vlastní firmu).
 */
interface EvalCase
{
    public function id(): string;

    /** Jméno druhu ({@see CaseKind}). */
    public function kind(): string;

    /**
     * Varianty, které jeden běh pustí; prázdné = jeden výstup proti modelu z konfigurace.
     *
     * @return list<string>
     */
    public function variants(): array;

    /**
     * Jeden běh. Volání modelu, ceny a odpovědi zapisuje `$calls`; z nich případ čte trajektorii.
     */
    public function run(CallLedger $calls): RunResult;
}
