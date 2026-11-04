<?php

namespace App\Domain\Conversation\Kinds\ProposalRef;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Log;

/**
 * Návrh do rozhovoru řemeslníka (otázka z tahu v režimu `tradesman`, jeho předání) se v rozhovoru
 * objeví na místě, kde vznikl: systém připíše záznam s odkazem na návrh. ID záznamu je odvozené
 * z návrhu, takže opakované zpracování druhý záznam nezaloží. Návrhy jiných subjektů (místnost,
 * soubor, termín) přejde.
 */
final readonly class ProposalEntries implements Consumer
{
    public function __construct(private Conversation $conversation) {}

    public function name(): string
    {
        return 'conversation.proposal_entries';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalRaised::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        if ($proposal === null || $proposal->subject_type !== ConversationSubject::NAME) {
            return;
        }
        $userId = strtolower($proposal->subject_id);
        $entry = new AppendEntry(EntryIds::derived("proposal_ref:{$proposal->id}"), $userId, ProposalRefKind::NAME, [], proposalId: $proposal->id, turnId: $proposal->turn_id);
        // Odmítnutí (uživatel mezitím přestal být členem) nesmí zastavit události firmy: návrh
        // zůstává v seznamu návrhů, jen nemá místo v rozhovoru.
        try {
            $result = UserContext::run($userId, fn () => $this->conversation->append(Actor::system($event->companyId), $entry));
            $reason = $result->ok() ? null : $result->reason;
        } catch (Rejection $e) {
            $reason = $e->getMessage();
        }

        if ($reason !== null) {
            Log::warning('Návrh nejde připsat do rozhovoru.', ['proposal_id' => $proposal->id, 'reason' => $reason]);
        }
    }
}
