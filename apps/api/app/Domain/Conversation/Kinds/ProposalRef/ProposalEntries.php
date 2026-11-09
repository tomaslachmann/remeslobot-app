<?php

namespace App\Domain\Conversation\Kinds\ProposalRef;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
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
 * zapisuje jeden konzument, proto je odpověď v rozhovoru vždy až za otázkou.
 *
 * Karta z tahu nad místností v žádném rozhovoru nevznikla. Po vyřízení dostane místo v rozhovoru toho,
 * kdo ji vyřídil (#802, zakladatel 9. 11. 2026: „Zapsat, bez nového tahu (Recommended)“): Bára o ní
 * v dalším tahu ví a po úspěšném odeslání sama nic nepíše. Když schválená karta neprojde (#823),
 * rozhodnutí s důvodem spustí tah stejně jako u karty z rozhovoru.
 * Když kartu z jeho rozhovoru vyřídí kolega, Bára mu to řekne jednou větou od modulu druhu návrhu (#777).
 * Návrhy bez tahu nebo s tahem, který se rozhovoru netýká, přejde.
 */
final readonly class ProposalEntries implements Consumer
{
    /** Kdo to vyřídil, když člen jméno nemá: uvnitř věty a bez rodu. */
    private const string UNNAMED_COLLEAGUE = 'někdo z firmy';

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

        if ($proposal === null) {
            return;
        }
        $userId = $this->owner($proposal);

        if ($userId !== null) {
            $raised ? $this->reference($event, $proposal, $userId) : $this->answer($event, $proposal, $userId);
        } elseif (! $raised) {
            $this->outcome($event, $proposal);
        }
    }

    /** Čí rozhovor je místem návrhu: uživatel soukromého subjektu, jinak rozhovor tahu, který návrh založil. */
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

        if (! $type instanceof SpokenAnswerType) {
            return;
        }
        // Rozhodnutí kolegy nejsou slova vlastníka rozhovoru: řekne mu to Bára (#777).
        if (! $this->privateSubject($proposal) && ($decider = $this->decider($proposal)) !== $userId) {
            if ($decider !== null) {
                $this->colleagueNotice($event, $proposal, $type, $decider, $userId);
            }

            return;
        }
        $said = $type->spokenAnswer($proposal);

        if ($said !== null) {
            $this->append($proposal, $userId, Actor::tradesman($event->companyId, $userId), new AppendEntry(EntryIds::derived("proposal_answer:{$proposal->id}"), $userId, TextUserKind::NAME, ['text' => $said], proposalId: $proposal->id));
        }
    }

    private function colleagueNotice(StoredEvent $event, Proposal $proposal, SpokenAnswerType $type, string $decider, string $userId): void
    {
        $text = $type->colleagueNotice($proposal, TradesmanProfile::accountName($decider) ?? self::UNNAMED_COLLEAGUE);

        if ($text !== null) {
            $this->append($proposal, $userId, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_colleague_notice:{$proposal->id}"), $userId, TextAssistantKind::NAME, ['text' => $text]));
        }
    }

    /** Karta, kterou nevyřídil člověk (stáhla ji Bára, zavřela se sama), záznam nemá. */
    private function outcome(StoredEvent $event, Proposal $proposal): void
    {
        $decider = $proposal->turn_id !== null && $this->origins->outcomeGoesToDecider($proposal->turn_id) ? $this->decider($proposal) : null;

        if ($decider !== null) {
            $this->append($proposal, $decider, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_outcome:{$proposal->id}"), $decider, ProposalOutcomeKind::NAME, [], proposalId: $proposal->id));

            if ($proposal->outcome === SettlementOutcome::Failed) {
                $this->answer($event, $proposal, $decider);
            }
        }
    }

    /** Kdo kartu vyřídil; stažení `answered_by` nemá, kdo ji zrušil, říká událost. */
    private function decider(Proposal $proposal): ?string
    {
        $person = $proposal->answered_by ?? $this->withdrawnBy->person($proposal->id);

        return $person === null ? null : strtolower($person);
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
