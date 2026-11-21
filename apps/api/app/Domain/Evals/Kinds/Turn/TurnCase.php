<?php

namespace App\Domain\Evals\Kinds\Turn;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\Customer\CustomerPersona;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\Trajectory\Trajectory;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use Closure;

/**
 * Případ druhu `turn` ({@see TurnKind}): seedovaná firma, tahy parťáka skutečnou smyčkou tahu,
 * volitelně simulovaný zákazník, a pak trajektorie a koncový stav. Běh pouští {@see TurnPlay}. Stejný případ
 * skládá i druh `dossier` (složka → rozhodnutí, #228), proto nese jméno druhu, ze kterého vznikl.
 */
final readonly class TurnCase implements EvalCase
{
    /**
     * @param  list<Closure(TurnWorld): void>  $fixtures  seedy v pořadí
     * @param  list<PreparedOutcome>  $outcome  kontroly koncového stavu
     */
    public function __construct(
        private string $id,
        public AssistantMode $mode,
        public string $company,
        public array $fixtures,
        public ?CustomerPersona $customer,
        public Trajectory $trajectory,
        public array $outcome,
        private TurnPlay $play,
        private string $kind = 'turn',
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        $this->play->assertSupported($this);
    }

    public function run(CallLedger $calls): RunResult
    {
        return $this->play->run($this, $calls);
    }
}
