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
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Proposals\WithdrawnBy;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Log;

/**
 * Návrhy v rozhovoru řemeslníka. Nový návrh (otázka z tahu v režimu `tradesman`, jeho předání, karta
 * z jeho tahu) se objeví na místě, kde vznikl: systém připíše záznam s odkazem na návrh. Odpověď na
 * to, s čím za ním parťák přišel, je řemeslníkova zpráva, stejně jako odeslaný text (zakladatel
 * 8. 11. 2026, #703, #761): tah pak spustí tatáž cesta jako po každé jeho zprávě, včetně souběhu
 * s tím, co zrovna napsal. Žádný tah nečeká na člověka (ADR 0041).
 *
 * ID záznamu je odvozené z návrhu, takže opakované zpracování druhý záznam nezaloží. Odkaz i odpověď
 * zapisuje jeden konzument, proto je odpověď v rozhovoru vždy až za otázkou. Návrhy, které s žádným
 * rozhovorem řemeslníka nesouvisí (z tahu pro zákazníka, bez tahu), přejde.
 */
final readonly class ProposalEntries implements Consumer
{
    public function __construct(private Conversation $conversation, private ProposalTypes $types, private TurnOrigins $origins, private ProposalSubjects $subjects, private WithdrawnBy $withdrawnBy) {}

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

        $userId = $proposal === null ? null : $this->owner($proposal);

        if ($proposal === null || $userId === null) {
            return;
        }
        $raised ? $this->reference($event, $proposal, $userId) : $this->answer($event, $proposal, $userId);
    }

    /**
     * Čí rozhovor je místem návrhu: uživatel soukromého subjektu, jinak rozhovor tahu, který návrh založil.
     * TODO(#631): kartu se subjektem věci (místnost, termín) z tahu `tradesman` zatím nezakládá žádný
     * nástroj; první budou zápisové nástroje řemeslníka.
     */
    private function owner(Proposal $proposal): ?string
    {
        if ($this->privateSubject($proposal)) {
            return strtolower($proposal->subject_id);
        }

        return $proposal->turn_id === null ? null : $this->origins->conversationOwner($proposal->turn_id);
    }

    /** Patří návrh jen uživateli subjektu, takže o něm nikdo jiný rozhodnout nemohl? */
    private function privateSubject(Proposal $proposal): bool
    {
        return $this->subjects->find($proposal->subject_type)?->ownedBySubjectUser() === true;
    }

    private function reference(StoredEvent $event, Proposal $proposal, string $userId): void
    {
        $this->append($proposal, $userId, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_ref:{$proposal->id}"), $userId, ProposalRefKind::NAME, [], proposalId: $proposal->id, turnId: $proposal->turn_id));
    }

    private function answer(StoredEvent $event, Proposal $proposal, string $userId): void
    {
        $type = $this->types->get($proposal->type);
        $said = $type instanceof SpokenAnswerType ? $type->spokenAnswer($proposal) : null;

        if ($said === null) {
            return;
        }
        // Kartu nad společnou věcí může vyřídit i kolega: jeho rozhodnutí nejsou slova vlastníka rozhovoru.
        // Stažení `answered_by` nemá, kdo kartu zrušil, říká událost.
        if (! $this->privateSubject($proposal) && strtolower((string) ($proposal->answered_by ?? $this->withdrawnBy->person($proposal->id))) !== $userId) {
            Log::info('Kartu vyřídil někdo jiný než vlastník rozhovoru.', ['proposal_id' => $proposal->id]);

            return;
        }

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
