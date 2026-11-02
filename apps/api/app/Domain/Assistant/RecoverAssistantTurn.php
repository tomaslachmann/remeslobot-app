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
 * zámkem subjektu jako {@see RunAssistantTurn}. Řemeslník se o selhání dozví vždy:
 *
 * - selhal tah (`$turnId`, `$attempt` z {@see TurnFailed}): ukončí ho zálohou `retries_exhausted`,
 *   jen když pořád běží v tomtéž pokusu (nový ani převzatý tah neukončí);
 * - job selhal bez tahu (vypršel ve frontě, spadl před založením tahu): běží-li na subjektu tah,
 *   jen pošle nový job, který ho převezme; jinak předá řemeslníkovi nezodpovězené vstupy
 *   (`not_started`) a pošle nový job, jednou na tytéž vstupy.
 *
 * Potom pošle job na vstupy, které čekají. Když selže i úklid tahu, {@see failed()} zkusí
 * poslední pojistku pod zámkem bez čekání.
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
            $this->rerun();
        }
    }

    /**
     * Poslední pojistka: pod zámkem subjektu bez čekání ukončí tah s jednoduchým předáním.
     * Drží-li zámek jiný worker, nebo nejde založit ani to, tah nechá běžet a pošle job, který
     * ho převezme (strop převzetí ho pak ukončí s předáním); opakuje se, dokud předání nevznikne.
     */
    public function failed(?Throwable $exception = null): void
    {
        if ($this->turnId === null) {
            Log::critical('Předání nezodpovězených vstupů řemeslníkovi selhalo; místnost zpracuje další podnět.', ['subject_id' => $this->subjectId, 'exception' => $exception]);

            return;
        }
        $turnId = $this->turnId;
        $pending = true;

        try {
            $locked = $this->lock()->attempt(function () use ($turnId, &$pending): void {
                $pending = app(AssistantTurns::class)->lastResort(
                    $this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turnId, (int) $this->attempt, FallbackReason::RetriesExhausted,
                );
            });
        } catch (Throwable $e) {
            // Nejde ani jednoduché předání: tah běží dál a zkusí se znovu (moje rozhodnutí, implementace).
            Log::critical('Poslední pojistka tahu selhala; tah zkusí další job.', ['turn_id' => $turnId, 'exception' => $e]);
            $locked = false;
        }

        if (! $locked || $pending) {
            $this->rerun();
        }
    }

    private function lock(): SubjectLock
    {
        return new SubjectLock($this->companyId, $this->subjectType, $this->subjectId);
    }

    private function rerun(): void
    {
        dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode));
    }
}
