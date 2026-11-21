<?php

namespace App\Domain\Assistant\StepLog;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;

/**
 * Příkaz, který Bára v tahu poslala a který `Actions::run` odmítl (`rejected`, `rejected_hard_limit`
 * v `action_invocations`), je v deníku krok „zahodil“ (zakladatel 10. 11. 2026 v #291: „Krok při
 * odmítnutí“; ADR 0038). Deník i Dny čtou jen kroky, takže je to jediné místo pravdy. Krok nese, jak
 * příkaz dopadl a proč, a jméno nástroje; zápis, původ a místo v rozhovoru řeší {@see TurnSteps}.
 *
 * Klíč je z volání nástroje a krok se pod ním zapíše jednou: odmítnutí konečné není, obnovený tah
 * pošle příkaz znovu a dostane nové odmítnutí, krok ale zůstane ten první (manažer v #291, 1. kolo
 * recenze #984).
 */
final readonly class RejectedCallSteps
{
    /** Výsledky příkazu, které jsou „zahodil“. */
    private const array DISCARDED = [Outcome::Rejected, Outcome::RejectedHardLimit];

    public function __construct(private Actions $actions, private TurnSteps $steps) {}

    /** Výsledek `$outcome` volání `$call` s klíčem `$callKey`, které v tahu `$turn` provedl aktér `$actor`. */
    public function record(AssistantTurn $turn, Actor $actor, string $callKey, ToolCall $call, ToolOutcome $outcome): void
    {
        if (! $outcome->isError || $outcome->actionInvocationId === null) {
            return;
        }
        $this->steps->record($turn, $actor, "{$callKey}:step:discarded", function () use ($turn, $actor, $call, $outcome): ?RecordStep {
            $command = $this->actions->outcomeOf($actor, (string) $outcome->actionInvocationId);

            return $command === null || ! in_array($command->outcome, self::DISCARDED, true) ? null : new RecordStep(
                StepKind::Discarded,
                result: ['outcome' => $command->outcome->value, 'reason' => $command->reason, 'tool' => $call->name],
                actionInvocationId: $command->invocationId,
                turnId: $turn->id,
            );
        });
    }
}
