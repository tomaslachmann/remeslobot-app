<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Společné jádro nástrojů, které zapíše rozhodnutí myslícího tahu (`stay_silent`, `revisit_at`):
 * třída rizika, režim, obnova po pádu a zápis přes {@see RecordDecision}. Jedno rozhodnutí končí
 * tah. Nástroj dodá jen definici, text po zápisu ({@see self::recorded()}) a případně čas.
 *
 * `stay_silent` je nástroj na odpověď Hlídače a do rady k počtu volání se nepočítá, proto neúspěšná podání
 * hlídá počítadlo pokusů ({@see AnswerAttempts}, jako `reply_customer`): s posledním pokusem tah skončí
 * a bez rozhodnutí ho dokončí záloha `no_decision`. Model tak nemůže zkoušet donekonečna.
 */
trait DecidesTurn
{
    public const string ALREADY_DECIDED = 'V tomhle tahu už jsi rozhodla, nic dalšího nedělej.';

    /** Kolik neúspěšných zápisů rozhodnutí tah unese; tím posledním pokusy došly. */
    public const int MAX_FAILED_CALLS = 2;

    public const string NO_ATTEMPTS = 'Rozhodnutí se zapsat nepodařilo, pokusy došly. Nic dalšího nedělej.';

    abstract public function name(): string;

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

        return $earlier === null ? null : $this->outcome($earlier, $run);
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
        ), $run->idempotencyKey), $run);
    }

    private function outcome(Result $result, ToolRun $run): ToolOutcome
    {
        if (! $result->ok()) {
            $failed = $this->failed($run, "Nezapsáno: {$result->reason}");

            // Odkaz na odmítnutý příkaz zůstane: deník z něj zapíše krok „zahodil“.
            return new ToolOutcome($failed->text, true, $result->invocationId, endsTurn: $failed->endsTurn);
        }

        return new ToolOutcome(
            ($result->data['recorded'] ?? false) === true ? $this->recorded() : self::ALREADY_DECIDED,
            actionInvocationId: $result->invocationId,
            endsTurn: true,
        );
    }

    /**
     * Zápis neprošel: s dalším pokusem dostane Bára důvod, s posledním tah končí. Obnovený tah, který přehrává
     * podání s už zapsaným neúspěchem, za něj druhý pokus neplatí (stejně jako `answer_search`).
     */
    private function failed(ToolRun $run, string $guide): ToolOutcome
    {
        $journal = app(TurnJournal::class);
        $attempts = new AnswerAttempts($journal, app(GateDecisions::class), $this->name(), self::MAX_FAILED_CALLS, self::NO_ATTEMPTS);

        return $journal->steps($run->turn)->hasResultUnder($run->idempotencyKey)
            ? $attempts->replayed($run->turn, $guide)
            : $attempts->failed($run->turn, $guide);
    }
}
