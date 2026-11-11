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
use Throwable;

/**
 * Příkaz, který Bára v tahu poslala a který `Actions::run` odmítl (`rejected`, `rejected_hard_limit`
 * v `action_invocations`), je v deníku krok „zahodil“ (zakladatel 10. 11. 2026 v #291: „Krok při
 * odmítnutí“; ADR 0038). Deník i Dny čtou jen kroky, takže je to jediné místo pravdy. Krok nese, jak
 * příkaz dopadl a proč, a jméno nástroje; místo má v rozhovoru toho, za koho Bára v tahu jednala
 * ({@see StepEntries::place()}).
 *
 * Klíč je z volání nástroje a krok se pod ním zapíše jednou: odmítnutí konečné není, obnovený tah
 * pošle příkaz znovu a dostane nové odmítnutí, krok ale zůstane ten první (manažer v #291, 1. kolo
 * recenze #984). Deník je stopa, ne podmínka tahu: když zápis selže, zaloguje se a tah jde dál.
 */
final readonly class RejectedCallSteps
{
    /** Výsledky příkazu, které jsou „zahodil“. */
    private const array DISCARDED = [Outcome::Rejected, Outcome::RejectedHardLimit];

    public function __construct(private Actions $actions, private Steps $steps, private StepEntries $entries) {}

    /** Výsledek `$outcome` volání `$call` s klíčem `$callKey`, které v tahu `$turn` provedl aktér `$actor`. */
    public function record(AssistantTurn $turn, Actor $actor, string $callKey, ToolCall $call, ToolOutcome $outcome): void
    {
        try {
            $this->write($turn, $actor, "{$callKey}:step:discarded", $call, $outcome);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function write(AssistantTurn $turn, Actor $actor, string $key, ToolCall $call, ToolOutcome $outcome): void
    {
        $command = ! $outcome->isError || $outcome->actionInvocationId === null ? null : $this->actions->outcomeOf($actor, $outcome->actionInvocationId);
        $system = Actor::system($turn->companyId);

        if ($command === null || ! in_array($command->outcome, self::DISCARDED, true)) {
            return;
        }
        // Obnovený tah krok nepřepisuje novým odmítnutím; místo v rozhovoru doplní, kdyby chybělo.
        $stepId = $this->steps->recordedUnder($system, $key) ?? $this->steps->record($system, new RecordStep(
            StepKind::Discarded,
            result: ['outcome' => $command->outcome->value, 'reason' => $command->reason, 'tool' => $call->name],
            actionInvocationId: $command->invocationId,
            turnId: $turn->id,
        ), $key)->data['step_id'] ?? null;
        $member = $actor->assistsUser() ? $actor->id : null;

        if (is_string($stepId)) {
            $this->entries->place($turn->companyId, $member, $stepId, $member === null ? null : $turn->id);
        }
    }
}
