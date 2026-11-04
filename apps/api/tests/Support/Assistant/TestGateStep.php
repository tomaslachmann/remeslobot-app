<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\GateSteps;
use App\Domain\Assistant\Gate\StepVerdict;

/**
 * Krok brány registrovaný jen v testu (za kroky aplikace): rozhodne `$verdict` a pamatuje si,
 * o kterých voláních rozhodoval. Tabulka ho obslouží bez jediné změny.
 */
final class TestGateStep implements GateStep
{
    public static ?StepVerdict $verdict = null;

    /** @var list<string> id volání, o kterých krok rozhodoval */
    public static array $asked = [];

    public static function register(StepVerdict $verdict): void
    {
        self::$verdict = $verdict;
        self::$asked = [];
        app()->tag([self::class], AssistantServiceProvider::GATE_STEPS);
        app()->forgetInstance(GateSteps::class);
    }

    public function name(): string
    {
        return 'test_step';
    }

    public function decide(GateCall $call): StepVerdict
    {
        self::$asked[] = $call->call->id;

        return self::$verdict ?? StepVerdict::pass();
    }
}
