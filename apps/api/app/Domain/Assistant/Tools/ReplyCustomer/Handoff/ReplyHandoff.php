<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Handoff;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\HandsOff;
use App\Domain\Assistant\Tools\ReplyCustomer\Draft\ReplyDraft;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\WaitingReply\WaitingReplyStands;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;

/**
 * Předání v odpovědi `reply_customer` (#629): Bára věc nechává na řemeslníkovi tvrzením, které umí
 * předat ({@see HandsOff}). Řemeslník dostane nejvýš jednu otázku s tématem a slevou, klíčem tahu, takže
 * po obnově druhá nevznikne. Samotné předání tah vyřídí samo: výsledek volání nese šablonu předání
 * (`ToolOutcome::$handover->template`) a pošle ji režim ({@see TurnMode::handOver()}) pod klíčem volání, záloha
 * tahu nevznikne (#1069). Vedle jiných tvrzení odpověď jde svou cestou ({@see ReplyDraft}) a otázka
 * vznikne vedle ní, jen když odpověď odejde hned. Odpověď, která by šla na kartu, se nepošle a předá se jen otázka:
 * na jednu zprávu zákazníka jedna karta (zakladatel 13. 12. 2026: „Jedna karta na zprávu (Doporučeno)“, ruší „Cena na
 * kartu, sleva otazkou“); Bára odpoví vcelku, až to ví.
 *
 * Bere se z kontejneru až při volání jako {@see ReplyDraft}.
 */
final readonly class ReplyHandoff
{
    public function __construct(
        private TurnJournal $journal,
        private ReplyClaims $replyClaims,
        private TurnQuestion $questions,
        private TurnHandoff $handoff,
        private TurnSources $sources,
        private AnswerRelay $relay,
    ) {}

    /**
     * Věc necháváme na řemeslníkovi a nic jiného zákazníkovi neříkáme: řeší se před složením odpovědi,
     * text modelu nikam nejde, kontrola ani místnost „mluvím jen já“ se ho netýkají. Tak dopadne samotné
     * předání i předání, u kterého modul druhu text Báry nepustí ani vedle jiných tvrzení
     * ({@see HandsOff::withholdsReply()}, #64): to se předá šablonou bez ohledu na počet předání, aby model
     * nedostal radu jedno vybrat a reklamaci nezahodil; ostatní předání i tvrzení odpadnou s textem. `$deferred` = brána
     * odpověď poslala na kartu: jedno předání pak vyřídí odpověď samo i vedle jiných tvrzení (jedna karta na zprávu).
     * `null` = odpověď pokračuje do {@see ReplyDraft::compose()}, tam se opraví i víc předání v jedné odpovědi.
     */
    public function handedOff(ToolCall $call, ToolRun $run, bool $deferred = false): ?ToolOutcome
    {
        $resolved = $this->claims($call, $run->turn);
        $withheld = $this->replyClaims->withheld($resolved);
        $topics = $this->handoffs($withheld ?: $resolved, $run->turn);
        $alone = $withheld !== [] || (($deferred || count($resolved) === 1) && count($topics) === 1);

        return $alone ? $this->handOff($call, $run, $topics[0]) : null;
    }

    /**
     * Témata tvrzení s oporou, která umí předat; jen když některé tvrzení předat umí, jinak se scénář
     * kvůli předání nečte.
     *
     * @return list<array<string, mixed>>
     */
    public function topics(ToolCall $call, AssistantTurn $turn): array
    {
        return $this->handoffs($this->claims($call, $turn), $turn);
    }

    /**
     * Předání vedle jiných tvrzení: otázka ({@see raise()}) vznikne až s odpovědí, která prošla, nebo když tah končí
     * bez ní (šablona od zálohy). Při dalším pokusu ještě ne, model odpověď přepíše. Když odpověď prošla
     * a řemeslník totéž už má ({@see known()}), dostane stejnou zprávu jako u samotného předání, pod vlastním klíčem:
     * klíč zprávy z volání patří zprávě o odeslané odpovědi. Bez odpovědi je to jedna karta s tématem,
     * zákazník dostal jen šablonu a řemeslník má vědět, o co šlo.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome  $reply
     * @param  array<string, mixed>  $topic
     */
    public function alongside(ToolCall $call, ToolRun $run, array|ToolOutcome $reply, array $topic): void
    {
        if ($reply instanceof ToolOutcome && ! $reply->endsTurn) {
            return;
        }
        $known = is_array($reply) ? $this->known($call, new ToolRun($run->turn, TurnKey::question($run->idempotencyKey), $run->actor()), $topic) : null;

        if ($known === null) {
            $this->raise($call, $run, $reply instanceof ToolOutcome && $this->templateFollows($run->turn), $topic);

            return;
        }
        $notice = $known->proposalId;

        if ($notice !== null && ! $this->journal->steps($run->turn)->hasProposal($notice)) {
            $this->journal->recordProposal($run->turn, $notice);
        }
    }

    /**
     * Samotné předání: řemeslník otázku ({@see raise()}), nebo, když totéž už má ({@see known()}), jen zprávu, že se
     * zákazník ozval znovu; odkaz v kroku tahu pak zálohu odradí od obyčejného předání. Zákazník v obou případech šablonu předání, kterou pošle režim.
     * Když otázka mezitím přestala čekat, výsledek šablonu nenese a tah skončí zálohou předání jako dřív.
     * Navazující tah šablonu neposílá ({@see templateFollows()}).
     *
     * @param  array<string, mixed>  $topic
     */
    private function handOff(ToolCall $call, ToolRun $run, array $topic): ToolOutcome
    {
        $known = $this->known($call, $run, $topic);
        $notified = $this->templateFollows($run->turn);
        $template = $notified ? new ToolTemplate(HandoffTemplate::NAME) : null;

        if ($known === null) {
            // Šablonu, kterou zastaví zákaz kontaktu (#1038), zákazník nedostane: předání to řekne řemeslníkovi.
            $secured = $this->raise($call, $run, $template !== null && ! app(CustomerDelivery::class)->refusedTemplate($run->turn, $template->name), $topic);

            return new ToolOutcome(ReplyCustomerTool::HANDED_OFF, endsTurn: true, handover: new ToolHandover(template: $template), cards: new ToolCards(pendingQuestion: $secured));
        }

        // Otázka mezitím přestala čekat (řemeslník ji vyřídil): šablona nejde, tah skončí zálohou předání
        // a řemeslník dostane nové předání, aby se dotaz neztratil.
        return new ToolOutcome(
            $known->text,
            $known->isError,
            proposalId: $known->proposalId,
            endsTurn: true,
            handover: new ToolHandover(template: $known->isError ? null : $template),
            cards: new ToolCards(pendingQuestion: $known->cards->pendingQuestion),
        );
    }

    /**
     * Má už řemeslník totéž rozhodnutí? Buď na něj čeká ({@see TurnHandoff::waiting()}), nebo na ně odpověděl a zpráva
     * s jeho odpovědí zákazníkovi čeká na schválení ({@see answered()}). Výsledek je pak tentýž: jen zpráva, že se
     * zákazník ozval. `null` = nová věc.
     *
     * @param  array<string, mixed>  $topic
     */
    private function known(ToolCall $call, ToolRun $run, array $topic): ?ToolOutcome
    {
        $waiting = $this->handoff->waiting($run->turn, $topic);
        if ($waiting !== null) {
            return $this->questions->waiting($call, $run, $waiting, ReplyCustomerTool::HANDED_OFF);
        }

        $answered = $this->answered($call, $run->turn, $topic);

        return $answered === null ? null : $this->questions->customerBack($call, $run, $answered, ReplyCustomerTool::HANDED_OFF);
    }

    /**
     * Odpověděl už řemeslník na tutéž žádost ({@see TurnHandoff::asksSame()}) a zpráva s odpovědí na něj čeká (#1819, živé
     * přehrání PR #2361)? Na „tak co ta sleva?“ Bára předávala znovu, i když čekající zprávu viděla, a řemeslník dostal otázku,
     * na kterou odpověděl; hrozila druhá sleva. Navazující tah sem nepatří: neptá se zákazník, ale Bára na odpověď, kterou
     * předává. Ani odpověď, kterou model čekající zprávu ruší: řemeslník by pak neměl ani zprávu, ani otázku.
     * Vrátí druh té zodpovězené otázky, nebo `null`.
     *
     * @param  array<string, mixed>  $topic
     */
    private function answered(ToolCall $call, AssistantTurn $turn, array $topic): ?string
    {
        if ($this->sources->of($turn)->followsUp() || WaitingReplyStands::withdrawsWaiting($call)) {
            return null;
        }
        $waiting = CompanyContext::run($turn->companyId, fn (): array => $this->relay->waiting($turn->companyId, $turn->subjectId));
        $same = array_find($waiting, fn (array $waits): bool => TurnHandoff::asksSame($waits['answer'], $topic));
        $kind = $same === null ? null : $same['answer']->payload['kind'] ?? null;

        return is_string($kind) ? $kind : null;
    }

    /**
     * Otázka předání; když modulu druhu stačí otázka, kterou tah už položil, druhá karta nevznikne (#830). Ani když
     * tah k témuž rozhodnutí zajistil otázku mimo tah (srážka po podržení, #1181): vrátí její druh, aby ji výsledek
     * nesl jako otázku u řemeslníka a záloha předání nevznikla.
     *
     * @param  array<string, mixed>  $topic
     */
    private function raise(ToolCall $call, ToolRun $run, bool $customerNotified, array $topic): ?string
    {
        $secured = $this->handoff->securedInTurn($run->turn, $topic);
        if ($secured === null && (! $this->replyClaims->questionSuffices($call) || ! $this->questions->askedIn($run->turn))) {
            $this->handoff->ask($run->turn, FallbackReason::NoCustomerReply, $customerNotified, [], $topic);
        }

        return $secured;
    }

    /**
     * Tvrzení odpovědi, jen když některé umí předat; jinak se scénář kvůli předání nečte.
     *
     * @return list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>
     */
    private function claims(ToolCall $call, AssistantTurn $turn): array
    {
        return $this->replyClaims->offersHandoff($call) ? $this->replyClaims->of($call, $turn)[1] : [];
    }

    /**
     * Témata předání; modul tématu čte data firmy (volby slevy z nabídky, #64), proto v kontextu firmy tahu.
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $resolved
     * @return list<array<string, mixed>>
     */
    private function handoffs(array $resolved, AssistantTurn $turn): array
    {
        return CompanyContext::run($turn->companyId, fn (): array => $this->replyClaims->handoffs($resolved));
    }

    /** Dostane zákazník šablonu předání? Záleží na zdroji tahu (navazující ji neposílá). */
    private function templateFollows(AssistantTurn $turn): bool
    {
        return $this->sources->of($turn)->templateOnFallback();
    }
}
