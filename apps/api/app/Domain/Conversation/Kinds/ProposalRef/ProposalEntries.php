<?php

namespace App\Domain\Conversation\Kinds\ProposalRef;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Log;

/**
 * Návrhy v rozhovoru řemeslníka. Nový návrh (otázka z tahu v režimu `tradesman`, jeho předání) se
 * objeví na místě, kde vznikl: systém připíše záznam s odkazem na návrh. Odpověď na otázku, kterou
 * parťák položil, je řemeslníkova zpráva, stejně jako odeslaný text (zakladatel 8. 11. 2026, #703):
 * tah pak spustí tatáž cesta jako po každé jeho zprávě, včetně souběhu s tím, co zrovna napsal.
 *
 * ID záznamu je odvozené z návrhu, takže opakované zpracování druhý záznam nezaloží. Odkaz i odpověď
 * zapisuje jeden konzument, proto je odpověď v rozhovoru vždy až za otázkou. Návrhy jiných subjektů
 * (místnost, soubor, termín) přejde.
 */
final readonly class ProposalEntries implements Consumer
{
    public function __construct(private Conversation $conversation, private ProposalTypes $types) {}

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
        $raised = $event->is(ProposalRaised::class);
        if (! $raised && ! $event->is(ProposalSettled::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        if ($proposal === null || $proposal->subject_type !== ConversationSubject::NAME) {
            return;
        }
        $raised ? $this->reference($event, $proposal) : $this->answer($event, $proposal);
    }

    private function reference(StoredEvent $event, Proposal $proposal): void
    {
        $userId = strtolower($proposal->subject_id);

        $this->append($proposal, $userId, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_ref:{$proposal->id}"), $userId, ProposalRefKind::NAME, [], proposalId: $proposal->id, turnId: $proposal->turn_id));
    }

    private function answer(StoredEvent $event, Proposal $proposal): void
    {
        $type = $this->types->get($proposal->type);
        $said = $type instanceof SpokenAnswerType ? $type->spokenAnswer($proposal) : null;

        if ($said === null) {
            return;
        }
        $userId = strtolower($proposal->subject_id);

        $this->append($proposal, $userId, Actor::tradesman($event->companyId, $userId), new AppendEntry(EntryIds::derived("proposal_answer:{$proposal->id}"), $userId, TextUserKind::NAME, ['text' => $said], proposalId: $proposal->id));
    }

    /**
     * Odmítnutí (uživatel mezitím přestal být členem) nesmí zastavit události firmy: návrh zůstává
     * v seznamu návrhů, jen nemá místo v rozhovoru.
     */
    private function append(Proposal $proposal, string $userId, Actor $actor, AppendEntry $entry): void
    {
        try {
            $result = UserContext::run($userId, fn () => $this->conversation->append($actor, $entry));
            $reason = $result->ok() ? null : $result->reason;
        } catch (Rejection $e) {
            $reason = $e->getMessage();
        }

        if ($reason !== null) {
            Log::warning('Návrh nejde připsat do rozhovoru.', ['proposal_id' => $proposal->id, 'reason' => $reason]);
        }
    }
}
