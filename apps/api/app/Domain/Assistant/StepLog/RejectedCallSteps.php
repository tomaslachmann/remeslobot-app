<?php

namespace App\Domain\Assistant\StepLog;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Conversation\Kinds\StepRef\StepEntries;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;

/**
 * Příkaz, který Bára v tahu poslala a který `Actions::run` odmítl (`rejected`, `rejected_hard_limit`
 * v `action_invocations`), je v deníku krok „zahodil“ (zakladatel 10. 11. 2026 v #291: „Krok při
 * odmítnutí“; ADR 0038). Deník i Dny čtou jen kroky, takže je to jediné místo pravdy. Krok nese, jak
 * příkaz dopadl a proč, a jméno nástroje; místo má v rozhovoru toho, za koho Bára v tahu jednala
 * ({@see StepEntries::place()}). Klíč je z volání nástroje, obnovený tah krok nezdvojí.
 */
final readonly class RejectedCallSteps
{
    /** Výsledky příkazu, které jsou „zahodil“. */
    private const array DISCARDED = [Outcome::Rejected, Outcome::RejectedHardLimit];

    public function __construct(private Actions $actions, private Steps $steps, private StepEntries $entries) {}

    /** Výsledek `$outcome` volání `$call` s klíčem `$callKey`, které v tahu `$turn` provedl aktér `$actor`. */
    public function record(AssistantTurn $turn, Actor $actor, string $callKey, ToolCall $call, ToolOutcome $outcome): void
    {
        $command = ! $outcome->isError || $outcome->actionInvocationId === null ? null : $this->actions->outcomeOf($actor, $outcome->actionInvocationId);

        if ($command === null || ! in_array($command->outcome, self::DISCARDED, true)) {
            return;
        }
        $step = $this->steps->record(Actor::system($turn->companyId), new RecordStep(
            StepKind::Discarded,
            result: ['outcome' => $command->outcome->value, 'reason' => $command->reason, 'tool' => $call->name],
            actionInvocationId: $command->invocationId,
            turnId: $turn->id,
        ), "{$callKey}:step:discarded");
        $stepId = $step->data['step_id'] ?? null;
        $member = $actor->assistsUser() ? $actor->id : null;

        if (is_string($stepId)) {
            $this->entries->place($turn->companyId, $member, $stepId, $member === null ? null : $turn->id);
        }
    }
}
