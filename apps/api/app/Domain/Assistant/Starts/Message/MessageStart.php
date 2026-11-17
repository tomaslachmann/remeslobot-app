<?php

namespace App\Domain\Assistant\Starts\Message;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\TurnCursor;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Běžný tah: odpoví najednou na všechny nezodpovězené vstupy subjektu z kanálů režimu, tedy na
 * vstupy po posledním, na který už tah téhož režimu odpověděl ({@see TurnCursor}). Rozsah vstupů
 * je v tahu od založení, takže zabírat nic nemusí.
 */
final readonly class MessageStart implements TurnStart
{
    public function __construct(
        private TurnCursor $cursor,
        private TurnJournal $journal,
        private TurnContext $context,
    ) {}

    public function name(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function open(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): ?AssistantTurn
    {
        [$after, $inputs] = $this->unanswered($companyId, $subject, $subjectId, $mode, $untilInputId);

        if ($inputs->isEmpty()) {
            return null;
        }

        return $this->journal->start(
            $companyId, $mode->mode(), $subject->name(), $subjectId, $after, $inputs->last()->id, $this->context->agentVersion($mode->mode()),
        ) ?? throw new RuntimeException("Na subjektu {$subject->name()} {$subjectId} mezitím začal jiný tah.");
    }

    public function take(AssistantTurn $turn): bool
    {
        return true;
    }

    /** Vstupy ze zpráv má tah od založení. */
    public function took(AssistantTurn $turn): bool
    {
        return true;
    }

    public function waiting(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): bool
    {
        return ! $this->unanswered($companyId, $subject, $subjectId, $mode)[1]->isEmpty();
    }

    public function range(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): array
    {
        [$after, $inputs] = $this->unanswered($companyId, $subject, $subjectId, $mode);

        return ['after_input_id' => $after, 'last_input_id' => $inputs->isEmpty() ? null : $inputs->last()->id];
    }

    /**
     * Vstupy subjektu pro režim po posledním, na který už tah režimu odpověděl (do
     * `$untilInputId` včetně, bez něj do konce), a ta pozice.
     *
     * @return array{?string, TurnInputs}
     */
    private function unanswered(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): array
    {
        $after = $this->cursor->answeredUntil($companyId, $mode->mode(), $subject->name(), $subjectId);
        $sources = $mode->sources();

        return [$after, CompanyContext::run($companyId, fn () => $subject->inputs($subjectId, $sources, $after, $untilInputId))];
    }
}
