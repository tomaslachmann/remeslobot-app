<?php

namespace App\Domain\Assistant\StepLog\DirectWrites;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\TurnSteps;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;

/**
 * Přímý zápis nástroje, který prošel, je v deníku krok „udělal“ (#1606; odmítnutý je „zahodil“, viz
 * `RejectedCallSteps`). Modul nástroje ({@see DirectWriteStep}) složí výsledek kroku z výsledku příkazu; nástroj bez
 * modulu krok nemá (čtení, zprávy, karty mají své kroky jinde). Zápis, původ a místo v rozhovoru řeší {@see TurnSteps}.
 *
 * Modul čte záznamy firmy tahu, proto běží v jejím kontextu. Klíč kroku je záznam příkazu, ne volání nástroje: opakovaná zpráva řemeslníka dá stejný příkaz (klíč z věty) a druhý
 * krok nevznikne, i když ji zpracuje jiný tah.
 */
final readonly class RecordDirectWrite
{
    public function __construct(private Actions $actions, private TurnSteps $steps, private DirectWriteSteps $modules) {}

    /** Výsledek `$outcome` volání `$call`, které v tahu `$turn` provedl aktér `$actor`. */
    public function record(AssistantTurn $turn, Actor $actor, ToolCall $call, ToolOutcome $outcome): void
    {
        $module = $this->modules->find($call->name);
        if ($module === null || $outcome->isError || $outcome->actionInvocationId === null) {
            return;
        }
        $invocationId = $outcome->actionInvocationId;

        $this->steps->record($turn, $actor, "direct_write:{$invocationId}", function () use ($module, $turn, $actor, $invocationId): ?RecordStep {
            $command = $this->actions->outcomeOf($actor, $invocationId);
            $result = $command === null || ! $command->ok() ? null : CompanyContext::run($turn->companyId, fn () => $module->result($command, $turn));

            return $result === null ? null : new RecordStep(StepKind::Did, result: $result, actionInvocationId: $invocationId, turnId: $turn->id);
        });
    }
}
