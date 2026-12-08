<?php

namespace App\Domain\Conversation\Kinds\ProposalRef;

use App\Domain\Actions\Actor;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\ProposalOutcome\ProposalOutcomeKind;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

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
 * v dalším tahu ví a po úspěšném odeslání sama nic nepíše. Když schválená karta neprojde (#823), spustí
 * tah sám výsledek od systému s fakty (ADR 0049, #1820), ne věta zapsaná za řemeslníka.
 * Když kartu z jeho rozhovoru vyřídí kolega, Bára mu to řekne jednou větou od modulu druhu návrhu (#777).
 * Návrhy bez tahu nebo s tahem, který se rozhovoru netýká, přejde. Kde má karta místo a kdy vyřízení spustí
 * tah, říká {@see CardConversation} (sdílí ho podnět z vyřízení).
 */
final readonly class ProposalEntries implements Consumer
{
    /** Kdo to vyřídil, když člen jméno nemá: uvnitř věty a bez rodu. */
    private const string UNNAMED_COLLEAGUE = 'někdo z firmy';

    public function __construct(private Conversation $conversation, private ProposalTypes $types, private CardConversation $cards) {}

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
        $userId = $this->cards->owner($proposal);

        if ($userId !== null) {
            $raised ? $this->reference($event, $proposal, $userId) : $this->answer($event, $proposal, $userId);
        } elseif (! $raised) {
            $this->outcome($event, $proposal);
        }
    }

    private function reference(StoredEvent $event, Proposal $proposal, string $userId): void
    {
        $this->append($proposal, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_ref:{$proposal->id}"), $userId, ProposalRefKind::NAME, [], proposalId: $proposal->id, turnId: $proposal->turn_id));
    }

    private function answer(StoredEvent $event, Proposal $proposal, string $userId): void
    {
        $type = $this->types->get($proposal->type);

        if (! $type instanceof SpokenAnswerType) {
            return;
        }
        // Rozhodnutí kolegy nejsou slova vlastníka rozhovoru: řekne mu to Bára (#777).
        if ($this->cards->byColleague($proposal, $userId)) {
            if (($decider = $this->cards->decider($proposal)) !== null) {
                $this->colleagueNotice($event, $proposal, $type, $decider, $userId);
            }

            return;
        }
        // TODO(#1828): karta z jeho rozhovoru dál píše větu za řemeslníka („Schváleno, je to hotové.“); výsledek od systému je krok K1b.
        $said = $type->spokenAnswer($proposal);

        if ($said !== null) {
            $this->append($proposal, Actor::tradesman($event->companyId, $userId), new AppendEntry(EntryIds::derived("proposal_answer:{$proposal->id}"), $userId, TextUserKind::NAME, ['text' => $said], proposalId: $proposal->id));
        }
    }

    private function colleagueNotice(StoredEvent $event, Proposal $proposal, SpokenAnswerType $type, string $decider, string $userId): void
    {
        $text = $type->colleagueNotice($proposal, TradesmanProfile::accountName($decider) ?? self::UNNAMED_COLLEAGUE);

        if ($text !== null) {
            $this->append($proposal, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_colleague_notice:{$proposal->id}"), $userId, TextAssistantKind::NAME, ['text' => $text]));
        }
    }

    /**
     * Karta, kterou nevyřídil člověk (stáhla ji Bára, zavřela se sama), záznam nemá. Neprovedená karta zapíše jeden
     * výsledek od systému, který tah spustí (#823, #1820): věta za řemeslníka se nepíše (ADR 0049, zásada 5). Tah spustí
     * i výsledek karty, na kterou odpověděl větou (#1821): vezme si ho tah, který na něj čekal, nebo další.
     */
    private function outcome(StoredEvent $event, Proposal $proposal): void
    {
        $decider = $this->cards->outcomeRecipient($proposal);

        if ($decider !== null) {
            $body = $this->cards->outcomeStartsTurn($proposal) ? [SystemInput::STARTS_TURN => true] : [];
            $this->append($proposal, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_outcome:{$proposal->id}"), $decider, ProposalOutcomeKind::NAME, $body, proposalId: $proposal->id));
        }
    }

    /** Návrh, který nejde připsat (uživatel mezitím přestal být členem), zůstává v seznamu návrhů, jen nemá místo v rozhovoru. */
    private function append(Proposal $proposal, Actor $actor, AppendEntry $entry): void
    {
        $this->conversation->appendFromEvent($actor, $entry, ['proposal_id' => $proposal->id]);
    }
}
