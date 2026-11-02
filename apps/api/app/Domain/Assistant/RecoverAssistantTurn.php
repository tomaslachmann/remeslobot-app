<?php

namespace App\Domain\Assistant;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Úklid po jobu tahu, který vyčerpal pokusy (V1 review #157), ve frontě `assistant` pod stejným
 * zámkem subjektu jako {@see RunAssistantTurn}:
 *
 * - selhal tah (`$turnId`, `$attempt` z {@see TurnFailed}): ukončí ho zálohou `retries_exhausted`
 *   s předáním, jen když pořád běží v tomtéž pokusu (nový ani převzatý tah neukončí);
 * - job selhal bez tahu (vypršel ve frontě): běží-li na subjektu tah, jen pošle nový job, který
 *   ho převezme; jinak vstupy zapíše jako tah skončený zálohou `not_started` s předáním.
 *
 * Potom pošle job na vstupy, které čekají. Když selže i úklid, {@see failed()} zkusí poslední
 * pojistku pod zámkem bez čekání a vždy nechá pokračování: job s rostoucím zpožděním. Konečnost
 * hlídá strop převzetí {@see AssistantTurns::HANDOFF_ATTEMPTS}.
 */
#[MaxExceptions(3)]
final class RecoverAssistantTurn implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
        public ?string $turnId = null,
        public ?int $attempt = null,
    ) {
        $this->onQueue('assistant');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [$this->lock()];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(AssistantTurns $turns): void
    {
        $rerun = $this->turnId === null
            ? $turns->recover($this->companyId, $this->subjectType, $this->subjectId, $this->mode)
            : $turns->abandon($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->turnId, (int) $this->attempt, FallbackReason::RetriesExhausted);

        if ($rerun) {
            $this->rerun(0);
        }
    }

    /**
     * Poslední pojistka. Bez tahu: zapíše `critical` a pošle job se zpožděním (vstupy zpracuje
     * běžný tah). S tahem: pod zámkem subjektu bez čekání ukončí tah s jednoduchým předáním.
     * Drží-li zámek jiný worker, pošle job, který tah převezme; když nejde založit ani jednoduché
     * předání, tah nechá běžet a pošle job se zpožděním rostoucím s pokusem.
     */
    public function failed(?Throwable $exception = null): void
    {
        $context = ['company_id' => $this->companyId, 'subject_type' => $this->subjectType, 'subject_id' => $this->subjectId];

        if ($this->turnId === null) {
            Log::critical('Úklid jobu bez tahu selhal; vstupy zpracuje další job.', [...$context, 'exception' => $exception]);
            $this->rerun(self::delayAfter(0));

            return;
        }
        $turnId = $this->turnId;
        $attempt = (int) $this->attempt;
        $pending = false;

        try {
            $locked = $this->lock()->attempt(function () use ($turnId, $attempt, &$pending): void {
                $pending = app(AssistantTurns::class)->lastResort(
                    $this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turnId, $attempt, FallbackReason::RetriesExhausted,
                );
            });
        } catch (Throwable $e) {
            Log::critical('Poslední pojistka tahu selhala; tah zkusí další job.', [...$context, 'turn_id' => $turnId, 'attempt' => $attempt, 'exception' => $e]);
            $this->rerun(self::delayAfter($attempt));

            return;
        }

        if (! $locked) {
            $this->rerun(SubjectLock::WAIT);
        } elseif ($pending) {
            $this->rerun(0);
        }
    }

    /** Zpoždění dalšího pokusu po selhání v sekundách: 2^pokus minut, nejvýš hodina (moje rozhodnutí, implementace). */
    public static function delayAfter(int $attempt): int
    {
        return min(2 ** max($attempt, 0), 60) * 60;
    }

    private function lock(): SubjectLock
    {
        return new SubjectLock($this->companyId, $this->subjectType, $this->subjectId);
    }

    private function rerun(int $delaySeconds): void
    {
        dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode))->delay($delaySeconds);
    }
}
