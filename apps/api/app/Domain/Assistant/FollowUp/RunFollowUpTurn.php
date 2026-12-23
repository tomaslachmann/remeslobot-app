<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RetriesAfterDelay;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\SubjectTurnJob;
use App\Domain\Assistant\TurnFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job navazujícího tahu k návrhu `$proposalId` (#731) ve frontě `assistant`, pod zámkem místnosti. Když
 * v místnosti běží jiný tah, dokončí ho a pošle se znovu. Tah se nesmí ztratit ani tehdy, když job
 * spadne na cizím tahu: {@see failed()} rozhoduje podle toho, jestli navazující tah vznikl, ne podle
 * výjimky. Po vyčerpání kol job cizí tah dokončí (když selže, ukončí ho zálohou) a řemeslník dostane
 * předání s `customer_notified: false`; karta předání v aplikaci mu pak řekne, že na předanou věc zákazník odpověď nemá.
 */
#[MaxExceptions(3)]
final class RunFollowUpTurn implements ShouldQueue, SubjectTurnJob
{
    use Queueable;
    use RetriesAfterDelay;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
        public string $proposalId,
        /** Kolo řetězu selhání; od {@see RecoverAssistantTurn::ROUNDS} se tah vzdá. */
        public int $round = 0,
    ) {
        $this->onQueue('assistant');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new SubjectLock($this->companyId, $this->subjectType, $this->subjectId)];
    }

    public function handle(AssistantTurns $turns, CustomerFollowUp $followUps): void
    {
        $room = $followUps->roomNow($this->companyId, $this->proposalId) ?? $this->subjectId;

        if ($room !== $this->subjectId) {
            // Místnost se mezitím přesměrovala a zámek patří té cílové.
            dispatch(new self($this->companyId, $this->subjectType, $room, $this->mode, $this->proposalId, $this->round));

            return;
        }
        if ($this->round >= RecoverAssistantTurn::ROUNDS) {
            $this->giveUp($turns, $followUps);

            return;
        }
        $waiting = ! $followUps->start($this->companyId, $this->mode, $this->subjectType, $this->subjectId, $this->proposalId);
        $more = $turns->run($this->companyId, $this->subjectType, $this->subjectId, $this->mode);

        if ($waiting) {
            dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->proposalId, $this->round));
        } elseif ($more) {
            dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
        }
    }

    /**
     * Selhal-li tah (i cizí, který job dokončoval) nebo navazující tah už vznikl, uklidí ho běžný úklid.
     * Dokud navazující tah nevznikl, nikdo jiný o něm neví, proto se job pošle znovu i vedle úklidu.
     */
    public function failed(?Throwable $exception = null): void
    {
        $turn = $exception instanceof TurnFailed ? $exception : null;
        $followedUp = app(TurnFollowUps::class)->exists($this->companyId, $this->proposalId);

        if ($turn !== null || $followedUp) {
            dispatch(new RecoverAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turn?->turnId, $turn?->attempt, $this->round, modelUnavailable: $turn->modelUnavailable ?? false));
        }
        if ($followedUp) {
            return;
        }
        $next = $this->round + 1;

        if ($next > RecoverAssistantTurn::ROUNDS) {
            Log::critical('Navazující tah se nepodařilo založit ani řemeslníkovi předat, že se zákazník nic nedozvěděl.', [...$this->context(), 'exception' => $exception]);

            return;
        }
        dispatch(new self($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->proposalId, $next))->delay(RecoverAssistantTurn::delayAfter($next));
    }

    /** Cizí tah by předání zablokoval, proto se napřed dokončí; pod zámkem místnosti ho nikdo jiný nevezme. */
    private function giveUp(AssistantTurns $turns, CustomerFollowUp $followUps): void
    {
        Log::critical('Navazující tah došel na strop kol, zákazník se odpověď nedozví.', $this->context());
        $more = $turns->isRunning($this->companyId, $this->subjectType, $this->subjectId) && $this->finishForeign($turns);

        if (! $followUps->start($this->companyId, $this->mode, $this->subjectType, $this->subjectId, $this->proposalId, giveUp: true)) {
            Log::critical('Řemeslníkovi nejde předat, že se zákazník nic nedozvěděl: v místnosti pořád běží jiný tah.', $this->context());
        }
        if ($more) {
            dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
        }
    }

    /** Dokončí běžící tah; selže-li, ukončí ho zálohou (na výpadku modelu tou, která zákazníkovi nic neposílá, #83). Vrátí, jestli čekají další vstupy. */
    private function finishForeign(AssistantTurns $turns): bool
    {
        try {
            return $turns->run($this->companyId, $this->subjectType, $this->subjectId, $this->mode);
        } catch (TurnFailed $failed) {
            return $turns->abandon($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $failed->turnId, $failed->attempt, FallbackReason::afterFailure($failed->modelUnavailable));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return ['company_id' => $this->companyId, 'subject_id' => $this->subjectId, 'proposal_id' => $this->proposalId, 'round' => $this->round];
    }
}
