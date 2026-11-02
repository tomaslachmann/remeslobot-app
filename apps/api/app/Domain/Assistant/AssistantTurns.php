<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Tahy parťáka nad subjektem (návrh §1.3, souběh H4). Na subjektu běží nejvýš jeden tah:
 * rozpracovaný (i po pádu workeru) se dokončí, jinak nový vezme všechny nezodpovězené vstupy
 * subjektu. Po tahu řekne, jestli mezitím nepřišly další; nový tah na ně spustí volající.
 * Souběžné běhy pro tentýž subjekt drží od sebe job ({@see RunAssistantTurn}) a v databázi
 * unikátní index běžícího tahu.
 */
final readonly class AssistantTurns
{
    public function __construct(
        private TurnSubjects $subjects,
        private TurnJournal $journal,
        private TurnModes $modes,
        private TurnContext $context,
        private TurnLoop $loop,
    ) {}

    /**
     * Dokončí rozpracovaný tah subjektu, nebo odpoví na nezodpovězené vstupy novým tahem
     * v režimu `$mode`. Vrátí, jestli po tahu zůstaly nezodpovězené vstupy.
     */
    public function run(string $companyId, string $subjectType, string $subjectId, AssistantMode $mode): bool
    {
        $subject = $this->subjects->get($subjectType);
        $turn = $this->journal->running($companyId, $subjectType, $subjectId) ?? $this->start($companyId, $subject, $subjectId, $mode);

        if ($turn !== null) {
            $this->loop->run($turn, $subject);
        }

        return ! $this->unanswered($companyId, $subject, $subjectId, $mode)[1]->isEmpty();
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

    /**
     * Vstupy subjektu pro režim po posledním, na který už tah odpověděl, a ta pozice.
     *
     * @return array{?string, TurnInputs}
     */
    private function unanswered(string $companyId, TurnSubject $subject, string $subjectId, AssistantMode $mode): array
    {
        $after = $this->journal->answeredUntil($companyId, $subject->name(), $subjectId);
        $sources = $this->modes->of($mode)->sources();

        return [$after, CompanyContext::run($companyId, fn () => $subject->inputs($subjectId, $sources, $after))];
    }
}
