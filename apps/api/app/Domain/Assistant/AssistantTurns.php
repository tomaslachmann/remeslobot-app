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

/**
 * Tahy parťáka nad subjektem (návrh §1.3, souběh H4). Na subjektu běží nejvýš jeden tah:
 * rozpracovaný (i po pádu workeru) se dokončí, jinak nový vezme nezodpovězené vstupy subjektu.
 * Po tahu řekne, jestli zůstaly další; nový tah na ně spustí volající. Souběžné běhy pro tentýž
 * subjekt drží od sebe zámek jobu ({@see SubjectLock}) a v databázi unikátní index běžícího tahu.
 *
 * Tah nikdy nezůstane `running` navždy: job, který vyčerpal pokusy, ho ukončí zálohou
 * ({@see AbandonAssistantTurn}), a kdyby se to ztratilo, ukončí ho další job po
 * {@see self::MAX_ATTEMPTS} převzetích (bez heartbeatu, počítá databáze).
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
    ) {}

    /**
     * Dokončí rozpracovaný tah subjektu (nad stropem převzetí ho ukončí zálohou), nebo odpoví
     * na nezodpovězené vstupy novým tahem v režimu `$mode`. Vrátí, jestli zůstaly nezodpovězené
     * vstupy.
     */
    public function run(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): bool
    {
        $subject = $this->subjects->get($subjectType);
        $turn = $this->journal->running($companyId, $subjectType, $subjectId) ?? $this->start($companyId, $subject, $subjectId, $mode);

        if ($turn !== null && $this->journal->attempt($turn) > self::MAX_ATTEMPTS) {
            $this->loop->abandon($turn, $subject, FallbackReason::ResumeLimit);
        } elseif ($turn !== null) {
            $this->loop->run($turn, $subject);
        }

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Ukončí běžící tah subjektu zálohou s důvodem `$reason`, bez volání modelu. Vrátí, jestli
     * po něm zůstaly nezodpovězené vstupy; když žádný tah neběžel, vrátí `false` (nový tah
     * spustí až další podnět, ať se selhání před založením tahu netočí dokola).
     */
    public function abandon(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode, FallbackReason $reason): bool
    {
        $subject = $this->subjects->get($subjectType);
        $turn = $this->journal->running($companyId, $subjectType, $subjectId);

        if ($turn === null) {
            return false;
        }
        $this->loop->abandon($turn, $subject, $reason);

        return $this->pending($companyId, $subject, $subjectId, $mode);
    }

    /**
     * Poslední pojistka, když selže i záloha: běžící tah subjektu skončí jako neúspěšný bez
     * předání. Řemeslník se o něm dozví jen z logu chyb.
     */
    public function end(string $companyId, string $subjectType, string $subjectId, FallbackReason $reason): void
    {
        $turn = $this->journal->running($companyId, $subjectType, $subjectId);

        if ($turn !== null) {
            $this->journal->finish($turn, TurnState::Failed, $reason->value);
        }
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
