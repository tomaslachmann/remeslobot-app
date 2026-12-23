<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outage\ModelOutage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Úklid po jobu tahu, který vyčerpal pokusy (V1 review #157), ve frontě režimu pod stejným
 * zámkem subjektu jako {@see RunAssistantTurn}:
 *
 * - selhal tah (`$turnId`, `$attempt` z {@see TurnFailed}): ukončí ho zálohou `retries_exhausted`
 *   s předáním, jen když pořád běží v tomtéž pokusu (nový ani převzatý tah neukončí);
 * - selhal tah, protože model neodpovídá (`$modelUnavailable`, #83): neukončí ho, odloží ho na další kolo řetězu
 *   ({@see ModelOutage}); zákazník nedostane nic a tah po obnově modelu doběhne. Až na stropu kol skončí zálohou
 *   `model_unavailable`, pořád bez zprávy zákazníkovi;
 * - job selhal bez tahu (vypršel ve frontě): běží-li na subjektu tah, pošle job, který ho
 *   převezme. Jinak poprvé jen zapamatuje hranici nezodpovězených vstupů (`$untilInputId`)
 *   a zkusí jednou nový tah, bez předání (rozhodnutí manažera: krátký výpadek workerů nemá
 *   poslat předání všem čekajícím zákazníkům); podruhé zapíše jako tah skončený zálohou
 *   `not_started` s předáním jen vstupy do hranice. Novější vstupy, které samy nevypršely,
 *   dostane normální tah.
 *
 * Řetěz selhání počítá `$round` (Run → Recover → Run …): každé další kolo čeká déle
 * ({@see delayAfter()}) a od {@see self::ROUNDS} se nový job už neposílá, zůstane `critical`
 * s firmou, subjektem a rozsahem vstupů. Další podnět začne od nuly; vstupy, které skončený tah
 * nezabral, ne ({@see next()}). Podněty, které řetěz nezabral, po jeho okně ({@see chainSeconds()})
 * probudí plánovač.
 */
#[MaxExceptions(3)]
final class RecoverAssistantTurn implements ShouldQueue, SubjectTurnJob
{
    use Queueable;
    use RetriesAfterDelay;

    /** Od kolikátého kola řetězu selhání se další job už neposílá (moje rozhodnutí, implementace). */
    public const int ROUNDS = AssistantTurns::HANDOFF_ATTEMPTS;

    public function __construct(
        public string $companyId,
        public string $subjectType,
        public string $subjectId,
        public AssistantMode $mode,
        public ?string $turnId = null,
        public ?int $attempt = null,
        public int $round = 0,
        /** Poslední vstup, který čekal při prvním vypršení; `null`, dokud žádný job bez tahu nevypršel. */
        public ?string $untilInputId = null,
        /** Selhal tah `$turnId` proto, že model neodpovídá ({@see TurnFailed::$modelUnavailable})? */
        public bool $modelUnavailable = false,
    ) {
        $this->onQueue(app(TurnModes::class)->of($mode)->queue());
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [$this->lock()];
    }

    public function handle(AssistantTurns $turns): void
    {
        $next = $this->round + 1;

        if ($this->turnId !== null && $this->modelUnavailable && $next < self::ROUNDS) {
            app(ModelOutage::class)->postpone($this->companyId, $this->subjectType, $this->subjectId, $this->turnId, (int) $this->attempt, fn () => $this->rerun($next, self::delayAfter($next), $this->untilInputId));

            return;
        }
        if ($this->turnId !== null) {
            if ($turns->abandon($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->turnId, (int) $this->attempt, $this->reason())) {
                $this->next();
            }

            return;
        }
        if ($turns->isRunning($this->companyId, $this->subjectType, $this->subjectId)) {
            $this->rerun($this->round + 1, 0, $this->untilInputId);

            return;
        }
        if ($this->untilInputId === null) {
            $until = $turns->unansweredRange($this->companyId, $this->subjectType, $this->subjectId, $this->mode)['last_input_id'];
            if ($until !== null) {
                $this->rerun($this->round + 1, 0, $until);
            }

            return;
        }
        if ($turns->recover($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $this->untilInputId)) {
            $this->next();
        }
    }

    /**
     * Poslední pojistka. Bez tahu: zapíše `critical` a pošle job dalšího kola se zpožděním.
     * S tahem: pod zámkem subjektu bez čekání ukončí tah s jednoduchým předáním. Drží-li zámek
     * jiný worker, pošle job, který tah převezme; když nejde založit ani jednoduché předání, tah
     * nechá běžet a pošle job dalšího kola se zpožděním.
     */
    public function failed(?Throwable $exception = null): void
    {
        $next = $this->round + 1;

        if ($this->turnId === null) {
            Log::critical('Úklid jobu bez tahu selhal; vstupy zkusí další kolo.', [...$this->context(), 'exception' => $exception]);
            $this->rerun($next, self::delayAfter($next), $this->untilInputId);

            return;
        }
        $turnId = $this->turnId;
        $attempt = (int) $this->attempt;
        $pending = false;

        try {
            $locked = $this->lock()->attempt(function () use ($turnId, $attempt, &$pending): void {
                $pending = app(AssistantTurns::class)->lastResort(
                    $this->companyId, $this->subjectType, $this->subjectId, $this->mode, $turnId, $attempt, $this->reason(),
                );
            });
        } catch (Throwable $e) {
            Log::critical('Poslední pojistka tahu selhala; tah zkusí další kolo.', [...$this->context(), 'turn_id' => $turnId, 'attempt' => $attempt, 'exception' => $e]);
            $this->rerun($next, self::delayAfter($next), $this->untilInputId);

            return;
        }

        if (! $locked) {
            $this->rerun($next, SubjectLock::WAIT, $this->untilInputId);
        } elseif ($pending) {
            $this->next();
        }
    }

    /**
     * Po skončeném tahu čekají vstupy: nové (tah svoje zabral) začnou řetěz od nuly, tytéž, které
     * tah nezabral ({@see AssistantTurns::retrying()}, #1093), pokračují dalším kolem se zpožděním,
     * ať řetěz nad vstupy, které nejde zabrat, má strop {@see self::ROUNDS}. Volá i
     * {@see RunAssistantTurn} po svém tahu.
     */
    public function next(): void
    {
        $next = $this->round + 1;

        if (app(AssistantTurns::class)->retrying($this->companyId, $this->subjectType, $this->subjectId, $this->mode)) {
            $this->rerun($next, self::delayAfter($next), $this->untilInputId);
        } else {
            $this->rerun(0, 0);
        }
    }

    /**
     * Okno řetězu selhání v sekundách, měřené od konce posledního tahu, který vstupy nezabral: součet
     * zpoždění všech kol ({@see delayAfter()}) a lhůta opakování jobu ({@see RunAssistantTurn::RETRY_MINUTES}).
     * Další kolo po tom tahu čeká nejvýš jedno zpoždění, součet všech kol je záměrná rezerva. Po okně
     * plánovač podnět, který řetěz nezabral, zase budí (#1093), i když řetěz skončil tiše. Přijatý limit:
     * když workery stojí, řetěz bez tahů (job i úklid vyprší, další kolo) může žít déle; nanejvýš pak
     * vznikne druhý job pod stejným zámkem subjektu, který začne od kola 0.
     */
    public static function chainSeconds(): int
    {
        return array_sum(array_map(self::delayAfter(...), range(1, self::ROUNDS - 1))) + RunAssistantTurn::RETRY_MINUTES * 60;
    }

    /** Zpoždění kola řetězu selhání v sekundách: 2^kolo minut, nejvýš hodina (moje rozhodnutí, implementace). */
    public static function delayAfter(int $round): int
    {
        return min(2 ** max($round, 0), 60) * 60;
    }

    /** Důvod zálohy selhaného tahu: model, který neodpovídal ani po všech kolech, zákazníkovi nic neposílá. */
    private function reason(): FallbackReason
    {
        return $this->modelUnavailable ? FallbackReason::ModelUnavailable : FallbackReason::RetriesExhausted;
    }

    private function lock(): SubjectLock
    {
        return new SubjectLock($this->companyId, $this->subjectType, $this->subjectId);
    }

    /**
     * Pošle job tahu kola `$round` s hranicí vstupů `$untilInputId`; od {@see self::ROUNDS} už ne
     * a nechá trvalou stopu v logu.
     */
    private function rerun(int $round, int $delaySeconds, ?string $untilInputId = null): void
    {
        if ($round >= self::ROUNDS) {
            Log::critical('Řetěz selhání tahu došel na strop kol; další job se neposílá, vstupy čekají na další podnět.', [...$this->context(), ...$this->inputs()]);

            return;
        }
        dispatch(new RunAssistantTurn($this->companyId, $this->subjectType, $this->subjectId, $this->mode, $round, $untilInputId))->delay($delaySeconds);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return ['company_id' => $this->companyId, 'subject_type' => $this->subjectType, 'subject_id' => $this->subjectId, 'round' => $this->round, 'until_input_id' => $this->untilInputId];
    }

    /**
     * Rozsah čekajících vstupů do stopy; když ho nejde přečíst, aspoň chyba.
     *
     * @return array<string, mixed>
     */
    private function inputs(): array
    {
        try {
            return app(AssistantTurns::class)->unansweredRange($this->companyId, $this->subjectType, $this->subjectId, $this->mode);
        } catch (Throwable $e) {
            return ['inputs_error' => $e->getMessage()];
        }
    }
}
