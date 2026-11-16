<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Assistant\Skips\TurnSkips;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tahy parťáka nad subjektem (návrh §1.3, souběh H4). Na subjektu běží nejvýš jeden tah:
 * rozpracovaný (i po pádu workeru) se dokončí, jinak začne nový. Jak začíná a co vezme, říká start
 * režimu ({@see TurnStart}, #1093). Po tahu řekne, jestli zůstaly další vstupy; nový tah na ně
 * spustí volající. Souběžné běhy pro tentýž subjekt drží od sebe zámek jobu ({@see SubjectLock})
 * a v databázi unikátní index běžícího tahu.
 *
 * Tah nikdy nezůstane `running` navždy: úklid po jobu ({@see RecoverAssistantTurn}) ukončí
 * selhaný tah zálohou s předáním řemeslníkovi, a kdyby se ztratil, ukončí ho další job po
 * {@see self::MAX_ATTEMPTS} převzetích (bez heartbeatu, počítá databáze). Řemeslník se
 * o selhání dozví předáním, když ho jde založit. Když nejde ani po
 * {@see self::HANDOFF_ATTEMPTS} převzetích, tah skončí `failed` s chybou
 * {@see self::HANDOFF_FAILED} (trvalá stopa na tahu) a logem `critical`, ať se nezacyklí
 * a místnost se neucpe.
 */
final readonly class AssistantTurns
{
    /** Kolikrát smí job vzít tentýž tah, než ho místo obnovy ukončí (moje rozhodnutí, implementace). */
    public const int MAX_ATTEMPTS = 5;

    /** Od kolikátého převzetí tah skončí i bez předání, když předání nejde založit (moje rozhodnutí, implementace). */
    public const int HANDOFF_ATTEMPTS = self::MAX_ATTEMPTS + 3;

    /** Chyba tahu, který skončil bez předání: stopa pro aplikaci a poradu (ADR 0044). */
    public const string HANDOFF_FAILED = 'handoff_failed';

    public function __construct(
        private TurnSubjects $subjects,
        private TurnJournal $journal,
        private TurnModes $modes,
        private TurnStarts $starts,
        private TurnLoop $loop,
        private TurnHandoff $handoff,
        private TurnSkips $skips,
    ) {}

    /**
     * Dokončí rozpracovaný tah subjektu (nad stropem převzetí ho ukončí zálohou), nebo začne nový
     * tah v režimu `$mode` startem režimu. Tah, který po zabrání vstupů nemá nad čím pracovat
     * ({@see TurnStart::take()}), skončí bez modelu; tah, kterému pojistka model nedovolí ({@see TurnSkip},
     * třeba denní strop tahů na zákazníka), skončí bez modelu zálohou s jejím důvodem. Vrátí, jestli na další
     * tah čekají vstupy.
     * Selhání tahu vyhodí jako {@see TurnFailed} s ID tahu a pokusem.
     */
    public function run(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): bool
    {
        $subject = $this->subjects->get($subjectType);
        // Převzatý tah může být jiného režimu a doběhne ve frontě jobu, který ho převzal (s jejím
        // timeoutem a backoffem). TODO(#1093): rozhodnout v části B, až Hlídač začne volat model.
        $turn = $this->journal->running($companyId, $subjectType, $subjectId) ?? $this->start($companyId, $subject, $subjectId, $mode);

        if ($turn !== null) {
            $attempt = $this->journal->attempt($turn);

            try {
                if ($attempt > self::MAX_ATTEMPTS) {
                    $this->end($turn, $attempt, FallbackReason::ResumeLimit, fn () => $this->loop->abandon($turn, $subject, FallbackReason::ResumeLimit));
                } elseif (! $this->take($turn)) {
                    $this->journal->finish($turn, TurnState::Done);
                } elseif (($skip = $this->skips->reason($turn)) !== null) {
                    $this->loop->abandon($turn, $subject, $skip);
                } else {
                    $this->loop->run($turn, $subject);
                }
            } catch (Throwable $e) {
                throw new TurnFailed($turn->id, $attempt, $e);
            }
        }

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Ukončí zálohou tah `$turnId`, jen když pořád běží v pokusu `$attempt` (nový ani převzatý
     * tah ne). Vrátí, jestli je potřeba další job (ukončil a čekají vstupy).
     */
    public function abandon(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode, string $turnId, int $attempt, FallbackReason $reason): bool
    {
        $subject = $this->subjects->get($subjectType);
        $turn = $this->same($companyId, $subjectType, $subjectId, $turnId, $attempt);

        if ($turn === null) {
            return false;
        }
        $this->end($turn, $attempt, $reason, fn () => $this->loop->abandon($turn, $subject, $reason));

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Řemeslník zrušil vstup `$inputId`: běžící tah, který na něj odpovídá, skončí `cancelled` bez
     * odpovědi a model se po zrušení už nevolá. Volání, které zrovna běží, se nepřeruší, jeho
     * výsledek se zahodí. Tah nad jiným vstupem běží dál.
     */
    public function cancel(string $companyId, string $subjectType, string $subjectId, string $inputId): void
    {
        $this->journal->cancelRunning($companyId, $subjectType, $subjectId, $inputId);
    }

    public function isRunning(string $companyId, string $subjectType, string $subjectId): bool
    {
        return $this->journal->running($companyId, $subjectType, $subjectId) !== null;
    }

    /**
     * Běží na subjektu tah režimu `$mode`, který naposledy žil v posledních `$maxAgeSeconds`?
     * Tah po pádu workeru zůstává `running`, proto se nehlásí donekonečna.
     */
    public function isReplying(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, int $maxAgeSeconds): bool
    {
        return $this->journal->runningSince($companyId, $mode, $subjectType, $subjectId, $maxAgeSeconds);
    }

    /**
     * Rozsah nezodpovězených vstupů subjektu (`after_input_id` výlučně, `last_input_id`), do logu.
     *
     * @return array{after_input_id: ?string, last_input_id: ?string}
     */
    public function unansweredRange(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): array
    {
        $module = $this->modes->of($mode);

        return $this->starts->of($module)->range($companyId, $this->subjects->get($subjectType), $subjectId, $module);
    }

    /**
     * Job pro vstupy do `$untilInputId` (včetně, hranice z prvního vypršení) vypršel podruhé,
     * aniž tah založil. Běžící tah nechá převzít dalším jobem (vrátí `true`). Jinak nezodpovězené
     * vstupy do hranice zapíše jako tah, který hned skončí zálohou `not_started` bez volání
     * modelu: řemeslník dostane předání tahu, kurzor se posune a tytéž vstupy už nevezme jiný
     * tah. Novější vstupy, které samy nevypršely, nechá dalšímu tahu. Vrátí, jestli čekají vstupy.
     */
    public function recover(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode, string $untilInputId): bool
    {
        if ($this->journal->running($companyId, $subjectType, $subjectId) !== null) {
            return true;
        }
        $subject = $this->subjects->get($subjectType);
        $turn = $this->start($companyId, $subject, $subjectId, $mode, $untilInputId);

        if ($turn !== null) {
            $this->loop->abandon($turn, $subject, FallbackReason::NotStarted);
        }

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Poslední pojistka, když selže i úklid tahu (volat jen pod zámkem subjektu): tah `$turnId`
     * v pokusu `$attempt` skončí `failed` s předáním v jednoduchém tvaru (důvod a rozsah vstupů).
     * Když nejde založit ani to, výjimka tah nechá běžet pro další pokus, nad
     * {@see self::HANDOFF_ATTEMPTS} skončí bez předání. Po předané odpovědi předání nevznikne,
     * řemeslník nemá co řešit ({@see TurnMode::answered()}). Vrátí, jestli čekají vstupy.
     */
    public function lastResort(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode, string $turnId, int $attempt, FallbackReason $reason): bool
    {
        $turn = $this->same($companyId, $subjectType, $subjectId, $turnId, $attempt);

        if ($turn !== null) {
            $this->end($turn, $attempt, $reason, function () use ($turn, $reason): void {
                if (! $this->modes->of($turn->mode)->answered($turn)) {
                    $this->handoff->lastResort($turn, $reason);
                }
                $this->journal->finish($turn, TurnState::Failed, $reason->value);
            });
        }

        return $this->pending($companyId, $this->subjects->get($subjectType), $subjectId, $mode);
    }

    /**
     * Ukončí tah zálohou `$fallBack`. Když záloha selže, výjimku pustí dál (další pokus); od
     * {@see self::HANDOFF_ATTEMPTS} převzetí ale tah ukončí `failed`, ať neucpe místnost: bez
     * předání se stopou {@see self::HANDOFF_FAILED}, s předáním (spadl až pozdější krok, třeba
     * šablona zákazníkovi) s důvodem zálohy `$reason`.
     *
     * @param-immediately-invoked-callable $fallBack
     */
    private function end(AssistantTurn $turn, int $attempt, FallbackReason $reason, Closure $fallBack): void
    {
        try {
            $fallBack();
        } catch (Throwable $e) {
            if ($attempt < self::HANDOFF_ATTEMPTS) {
                throw $e;
            }
            $handedOff = $this->handoff->exists($turn);
            Log::critical($handedOff ? 'Záloha tahu po předání selhala, tah končí.' : 'Předání řemeslníkovi se nepodařilo, tah končí bez něj.', [
                'company_id' => $turn->companyId, 'turn_id' => $turn->id, 'subject_id' => $turn->subjectId,
                'after_input_id' => $turn->afterInputId, 'last_input_id' => $turn->lastInputId, 'exception' => $e,
            ]);
            $this->journal->finish($turn, TurnState::Failed, $handedOff ? $reason->value : self::HANDOFF_FAILED);
        }
    }

    /** Běžící tah subjektu, jen když je to `$turnId` a pořád v pokusu `$attempt`. */
    private function same(string $companyId, string $subjectType, string $subjectId, string $turnId, int $attempt): ?AssistantTurn
    {
        $turn = $this->journal->running($companyId, $subjectType, $subjectId);

        return $turn !== null && $turn->id === $turnId && $this->journal->attempts($turn) === $attempt ? $turn : null;
    }

    private function start(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode, ?string $untilInputId = null): ?AssistantTurn
    {
        $module = $this->modes->of($mode);

        return $this->starts->of($module)->open($companyId, $subject, $subjectId, $module, $untilInputId);
    }

    /**
     * Zabere vstupy tahu startem jeho podnětu. Tah, jehož podnět nezačíná startem (navazující tah),
     * má vstupy od založení.
     */
    private function take(AssistantTurn $turn): bool
    {
        return $this->starts->find($turn->trigger)?->take($turn) ?? true;
    }

    private function pending(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode): bool
    {
        $module = $this->modes->of($mode);

        return $this->starts->of($module)->waiting($companyId, $subject, $subjectId, $module);
    }
}
