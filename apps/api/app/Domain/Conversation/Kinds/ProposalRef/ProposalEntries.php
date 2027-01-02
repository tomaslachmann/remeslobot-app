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
use App\Domain\Proposals\Events\ProposalWithdrawn;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use App\Domain\Rules\Authorization\Inform;

/**
 * Návrhy v rozhovoru řemeslníka. Nový návrh (otázka z tahu v režimu `tradesman`, jeho předání, karta
 * z jeho tahu) se objeví na místě, kde vznikl: systém připíše záznam s odkazem na návrh. Po vyřízení
 * je jeho zprávou jen to, co do karty sám napsal; ťuknutí i odpověď větou zapíšou výsledek od systému
 * (zakladatel 6. 12. 2026: „Stav na kartě, žádná bublina (Doporučeno)“, #1828, ADR 0049 zásada 5). Tah pak
 * spustí tatáž cesta jako po každé jeho zprávě (#703, #761), včetně souběhu s tím, co zrovna napsal.
 * Žádný tah nečeká na člověka (ADR 0041).
 *
 * ID záznamu je odvozené z návrhu, takže opakované zpracování druhý záznam nezaloží. Odkaz i odpověď
 * zapisuje jeden konzument, proto je odpověď v rozhovoru vždy až za otázkou.
 *
 * Karta z tahu nad místností ani karta bez tahu (založil ji kód: strop zpráv, víkendová práce, nepotvrzený termín)
 * v žádném rozhovoru nevznikla. Po vyřízení dostane místo v rozhovoru toho,
 * kdo ji vyřídil (#802, zakladatel 9. 11. 2026: „Zapsat, bez nového tahu (Recommended)“; #1819): Bára o ní
 * v dalším tahu ví a po úspěšném odeslání sama nic nepíše. Když schválená karta neprojde (#823), spustí
 * tah sám výsledek od systému s fakty (ADR 0049, #1820), ne věta zapsaná za řemeslníka.
 * Když kartu z jeho rozhovoru vyřídí kolega, Bára mu to řekne jednou větou od modulu druhu návrhu (#777).
 * Karta stažená s důvodem ({@see WithdrawalReasons}, třeba nahrazená jeho úpravou na kartě, #2055, nebo stažená systémem bez
 * člověka, #1717 A3, zakladatel 18. 12. 2026: „Fakt jen pro Báru (Doporučeno)“) zapíše výsledek od systému do rozhovoru
 * toho, za koho se stáhla, bez tahu: Bára to uvidí v dalším tahu, nic mu kvůli tomu nepíše a aplikace záznam neukazuje. Zapíše ho už
 * stažení ({@see ProposalWithdrawn}), ne až vyřízení exekutorem: nástupce vzniká týmž příkazem hned po stažení, takže
 * záznam stažení je v rozhovoru před odkazem na nástupce, v pořadí, v jakém se to stalo (#1717).
 * Návrhy z tahu, který se rozhovoru netýká (diktát, hledání, neznámý tah), přejde. Kde má karta místo a kdy vyřízení spustí
 * tah, říká {@see CardConversation} (sdílí ho podnět z vyřízení).
 */
final readonly class ProposalEntries implements Consumer
{
    /** Kdo to vyřídil, když člen jméno nemá: uvnitř věty a bez rodu. */
    private const string UNNAMED_COLLEAGUE = 'někdo z firmy';

    public function __construct(private Conversation $conversation, private ProposalTypes $types, private CardConversation $cards, private WithdrawalReasons $withdrawals) {}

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
        $withdrawn = $event->is(ProposalWithdrawn::class);
        if (! $raised && ! $withdrawn && ! $event->is(ProposalSettled::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);

        // Návrh, který je jen v deníku, v rozhovoru místo nemá.
        if ($proposal === null || $proposal->inform === Inform::Log) {
            return;
        }
        $noted = $raised ? null : $this->withdrawals->recipientOf($proposal);
        if ($withdrawn && $noted !== null) {
            $this->appendOutcome($event, $proposal, $noted, []);
        }
        // Stažení bez příjemce čeká na vyřízení; stažení s příjemcem zapsalo záznam už při stažení a vyřízení nic nepřidá.
        if ($withdrawn || $noted !== null) {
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

    /**
     * Vyřízená karta z jeho rozhovoru (#1828, ADR 0049 zásady 4 a 5): co do karty sám napsal, je jeho zpráva; jinak
     * (ťuknutí, odpověď větou v rozhovoru) výsledek od systému, ne věta za něj. Obojí spustí tah, jen když to říká
     * {@see CardConversation::outcomeStartsTurn()}.
     */
    private function answer(StoredEvent $event, Proposal $proposal, string $userId): void
    {
        $type = $this->types->find($proposal->type);

        // Rozhodnutí kolegy nejsou slova vlastníka rozhovoru: řekne mu to Bára (#777).
        if ($this->cards->byColleague($proposal, $userId)) {
            if ($type instanceof SpokenAnswerType && ($decider = $this->cards->decider($proposal)) !== null) {
                $this->colleagueNotice($event, $proposal, $type, $decider, $userId);
            }

            return;
        }
        if (! $this->cards->outcomeStartsTurn($proposal)) {
            return;
        }
        $typed = Answer::typedOnCard($proposal->answer ?? []);

        if ($typed !== null) {
            // Zařízení slov z karty zná server jen z podpisu odpovědi (#1633); nepodepsaná odpověď ho nenese.
            $device = $proposal->answered_by_device_id === null ? [] : [TextUserKind::DEVICE => $proposal->answered_by_device_id];
            $this->append($proposal, Actor::onBehalfOfTradesman($event->companyId, $userId), new AppendEntry(EntryIds::derived("proposal_answer:{$proposal->id}"), $userId, TextUserKind::NAME, ['text' => $typed, ...$device], proposalId: $proposal->id));

            return;
        }
        $this->appendOutcome($event, $proposal, $userId, [SystemInput::STARTS_TURN => true]);
    }

    /** ID věty o vyřízení karty `$proposalId` kolegou: záznam odkaz na kartu nenese, najde ho podle něj výmaz člověka (#1569). */
    public static function colleagueNoticeId(string $proposalId): string
    {
        return EntryIds::derived("proposal_colleague_notice:{$proposalId}");
    }

    private function colleagueNotice(StoredEvent $event, Proposal $proposal, SpokenAnswerType $type, string $decider, string $userId): void
    {
        $text = $type->colleagueNotice($proposal, TradesmanProfile::accountName($decider) ?? self::UNNAMED_COLLEAGUE);

        if ($text !== null) {
            $this->append($proposal, Actor::system($event->companyId), new AppendEntry(self::colleagueNoticeId($proposal->id), $userId, TextAssistantKind::NAME, ['text' => $text]));
        }
    }

    /**
     * Karta, kterou nevyřídil člověk (stáhla ji Bára nebo systém), má záznam už ze stažení; když nemá za koho (karta
     * z místnosti nebo od kódu stažená systémem), žádný (#1717 A3). Neprovedená karta zapíše jeden
     * výsledek od systému, který tah spustí (#823, #1820): věta za řemeslníka se nepíše (ADR 0049, zásada 5). Tah spustí
     * i výsledek karty, na kterou odpověděl větou (#1821): vezme si ho tah, který na něj čekal, nebo další.
     */
    private function outcome(StoredEvent $event, Proposal $proposal): void
    {
        $decider = $this->cards->outcomeRecipient($proposal);

        if ($decider !== null) {
            $this->appendOutcome($event, $proposal, $decider, $this->cards->outcomeStartsTurn($proposal) ? [SystemInput::STARTS_TURN => true] : []);
        }
    }

    /**
     * Výsledek karty od systému v rozhovoru `$userId` (#1820, #1828): jeden záznam na kartu, slova řemeslníka to nejsou.
     *
     * @param  array<string, true>  $body
     */
    private function appendOutcome(StoredEvent $event, Proposal $proposal, string $userId, array $body): void
    {
        $this->append($proposal, Actor::system($event->companyId), new AppendEntry(EntryIds::derived("proposal_outcome:{$proposal->id}"), $userId, ProposalOutcomeKind::NAME, $body, proposalId: $proposal->id));
    }

    /** Návrh, který nejde připsat (uživatel mezitím přestal být členem), zůstává v seznamu návrhů, jen nemá místo v rozhovoru. */
    private function append(Proposal $proposal, Actor $actor, AppendEntry $entry): void
    {
        $this->conversation->appendFromEvent($actor, $entry, ['proposal_id' => $proposal->id]);
    }
}
