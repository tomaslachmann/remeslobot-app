<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Společné jádro nástrojů, které zapíše rozhodnutí myslícího tahu (`stay_silent`, `revisit_at`):
 * třída rizika, režim, obnova po pádu a zápis přes {@see RecordDecision}. Jedno rozhodnutí končí
 * tah. Nástroj dodá jen definici, text po zápisu ({@see self::recorded()}) a případně čas.
 */
trait DecidesTurn
{
    public const string ALREADY_DECIDED = 'V tomhle tahu už jsi rozhodla, nic dalšího nedělej.';

    abstract private function recorded(): string;

    public function riskType(): string
    {
        return RecordDecision::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    /**
     * Výsledek rozhodnutí zapsaného dřív pod týmž klíčem, nebo `null`. Obnova po pádu ho bere před
     * čímkoli, co závisí na „teď“ (čas, den firmy): jinak by se vstup příkazu lišil a klíč by skončil
     * konfliktem místo uloženého výsledku.
     */
    private function earlier(ToolRun $run): ?ToolOutcome
    {
        $earlier = app(Actions::class)->completed($run->actor(), RecordDecision::class, $run->idempotencyKey);

        return $earlier === null ? null : $this->outcome($earlier);
    }

    /** Zapíše rozhodnutí `$kind` k subjektu tahu; `$when` jen u `revisit`. */
    private function decide(ToolCall $call, ToolRun $run, DecisionKind $kind, ?CarbonImmutable $when = null): ToolOutcome
    {
        $reference = $when ?? CarbonImmutable::now();
        $localDate = CompanyContext::run($run->turn->companyId, fn (): string => $reference->setTimezone(TurnClock::timezone()->name)->toDateString());

        return $this->outcome(app(Actions::class)->run($run->actor(), new RecordDecision(
            $run->turn->id, $run->turn->subjectType, $run->turn->subjectId, $kind,
            DecisionReason::fromModel($call->input['reason'] ?? null),
            $localDate,
            $when?->toIso8601ZuluString('microsecond'),
        ), $run->idempotencyKey));
    }

    private function outcome(Result $result): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nezapsáno: {$result->reason}");
        }

        return new ToolOutcome(
            ($result->data['recorded'] ?? false) === true ? $this->recorded() : self::ALREADY_DECIDED,
            actionInvocationId: $result->invocationId,
            endsTurn: true,
        );
    }
}
