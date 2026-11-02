<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;
use Throwable;

/**
 * Tahy parťáka nad subjektem (návrh §1.3, souběh H4). Na subjektu běží nejvýš jeden tah:
 * rozpracovaný (i po pádu workeru) se dokončí, jinak nový vezme nezodpovězené vstupy subjektu.
 * Po tahu řekne, jestli zůstaly další; nový tah na ně spustí volající. Souběžné běhy pro tentýž
 * subjekt drží od sebe zámek jobu ({@see SubjectLock}) a v databázi unikátní index běžícího tahu.
 *
 * Tah nikdy nezůstane `running` navždy a řemeslník se o selhání dozví vždy: úklid po jobu
 * ({@see RecoverAssistantTurn}) ukončí selhaný tah zálohou, a kdyby se ztratil, ukončí ho další
 * job po {@see self::MAX_ATTEMPTS} převzetích (bez heartbeatu, počítá databáze).
 */
final readonly class AssistantTurns
{
    /** Kolikrát smí job vzít tentýž tah, než ho místo obnovy ukončí (moje rozhodnutí, implementace). */
    public const int MAX_ATTEMPTS = 5;

    public function __construct(
        private TurnSubjects $subjects,
        private TurnJournal $journal,
        private TurnModes $modes,
        private TurnContext $context,
        private TurnLoop $loop,
        private TurnHandoff $handoff,
    ) {}

    /**
     * Dokončí rozpracovaný tah subjektu (nad stropem převzetí ho ukončí zálohou), nebo odpoví
     * na nezodpovězené vstupy novým tahem v režimu `$mode`. Vrátí, jestli zůstaly nezodpovězené
     * vstupy. Selhání tahu vyhodí jako {@see TurnFailed} s ID tahu a pokusem.
     */
    public function run(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): bool
    {
        $subject = $this->subjects->get($subjectType);
        $turn = $this->journal->running($companyId, $subjectType, $subjectId) ?? $this->start($companyId, $subject, $subjectId, $mode);

        if ($turn !== null) {
            $attempt = $this->journal->attempt($turn);

            try {
                if ($attempt > self::MAX_ATTEMPTS) {
                    $this->loop->abandon($turn, $subject, FallbackReason::ResumeLimit);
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
        $this->loop->abandon($turn, $subject, $reason);

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Job selhal bez tahu (vypršel ve frontě, spadl před založením). Běžící tah nechá převzít
     * dalším jobem; jinak předá řemeslníkovi nezodpovězené vstupy. Vrátí, jestli poslat další
     * job: jednou na tytéž vstupy, ať se selhání netočí dokola.
     */
    public function recover(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): bool
    {
        if ($this->journal->running($companyId, $subjectType, $subjectId) !== null) {
            return true;
        }
        [$after, $inputs] = $this->unanswered($companyId, $this->subjects->get($subjectType), $subjectId, $mode);

        return ! $inputs->isEmpty()
            && $this->handoff->inputs($companyId, $subjectType, $subjectId, $after, $inputs->last()->id, FallbackReason::NotStarted);
    }

    /**
     * Poslední pojistka, když selže i úklid tahu (volat jen pod zámkem subjektu): tah `$turnId`
     * v pokusu `$attempt` skončí `failed` s předáním v jednoduchém tvaru (důvod a rozsah vstupů).
     * Bez předání tah neukončí: když nejde založit ani to, výjimka ho nechá běžet pro další pokus.
     * Vrátí, jestli čekají vstupy.
     */
    public function lastResort(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode, string $turnId, int $attempt, FallbackReason $reason): bool
    {
        $turn = $this->same($companyId, $subjectType, $subjectId, $turnId, $attempt);

        if ($turn !== null) {
            $this->handoff->lastResort($turn, $reason);
            $this->journal->finish($turn, TurnState::Failed, $reason->value);
        }

        return $this->pending($companyId, $this->subjects->get($subjectType), $subjectId, $mode);
    }

    /** Běžící tah subjektu, jen když je to `$turnId` a pořád v pokusu `$attempt`. */
    private function same(string $companyId, string $subjectType, string $subjectId, string $turnId, int $attempt): ?AssistantTurn
    {
        $turn = $this->journal->running($companyId, $subjectType, $subjectId);

        return $turn !== null && $turn->id === $turnId && $this->journal->attempts($turn) === $attempt ? $turn : null;
    }

    private function start(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode): ?AssistantTurn
    {
        [$after, $inputs] = $this->unanswered($companyId, $subject, $subjectId, $mode);

        if ($inputs->isEmpty()) {
            return null;
        }

        return $this->journal->start(
            $companyId, $mode, $subject->name(), $subjectId, $after, $inputs->last()->id, $this->context->agentVersion($mode),
        ) ?? throw new RuntimeException("Na subjektu {$subject->name()} {$subjectId} mezitím začal jiný tah.");
    }

    private function pending(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode): bool
    {
        return ! $this->unanswered($companyId, $subject, $subjectId, $mode)[1]->isEmpty();
    }

    /**
     * Vstupy subjektu pro režim po posledním, na který už tah režimu odpověděl, a ta pozice.
     *
     * @return array{?string, TurnInputs}
     */
    private function unanswered(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode): array
    {
        $after = $this->journal->answeredUntil($companyId, $mode, $subject->name(), $subjectId);
        $sources = $this->modes->of($mode)->sources();

        return [$after, CompanyContext::run($companyId, fn () => $subject->inputs($subjectId, $sources, $after))];
    }
}
