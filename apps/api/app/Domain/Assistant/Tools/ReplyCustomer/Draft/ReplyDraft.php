<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): pokusy ({@see ReplyAttempts}), místnost, tvrzení
 * ověřená scénářem, strop verdiktu z brány, kontrakt zástupných míst a kontrolní volání. Jediná cesta pro
 * odpověď, která odejde hned, i pro odpověď na kartu schválení (#630): řemeslník schvaluje text, který
 * prošel stejnou kontrolou. Nic neposílá; jen u tvrzení `handoff` může založit otázku předání ({@see raise()})
 * ({@see compose()}, {@see handedOff()}). Vrátí hotovou odpověď, nebo výsledek pro model.
 * Hotová odpověď je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí),
 * `draft` (text modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení, jak je poslal model).
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
 *
 * TODO(#216): předání vyčlenit do vlastní třídy, až záloha zmizí a tvrzení `handoff` bude posílat i šablonu.
 */
final readonly class ReplyDraft
{
    public function __construct(
        private TurnJournal $journal,
        private ReplyAttempts $attempts,
        private ReplyClaims $replyClaims,
        private ClaimCheck $check,
        private CheckFacts $facts,
        private TurnQuestion $questions,
        private TurnHandoff $handoff,
        private TurnSources $sources,
    ) {}

    /**
     * Odpověď po kontrole, nebo proč neprošla (s dalším pokusem, nebo s koncem tahu). `$sends` = odpověď
     * odejde hned a nesmí slibovat víc, než pustila brána; na kartu jde odpověď pod stropem „navrhni“,
     * nic neposílá a schválí ji řemeslník.
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    public function compose(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        $topics = $this->replyClaims->handoffs($this->handoffClaims($call, $run->turn));
        $reply = (count($topics) > 1 ? $this->attempts->malformed($run->turn, ReplyCustomerTool::ONE_HANDOFF) : null)
            ?? $this->refusal($run->turn) ?? $this->notSent($run) ?? $this->checked($call, $run, $sends);

        if (count($topics) === 1) {
            $this->askAlongside($call, $run, $reply, $topics[0]);
        }

        return $reply;
    }

    /**
     * Věc necháváme na řemeslníkovi a nic jiného zákazníkovi neříkáme (#629): řeší se před složením
     * odpovědi, text modelu nikam nejde, kontrola ani místnost „mluvím jen já“ se ho netýkají. `null` =
     * odpověď pokračuje do {@see compose()}, tam se opraví i víc předání v jedné odpovědi.
     */
    public function handedOff(ToolCall $call, ToolRun $run): ?ToolOutcome
    {
        $resolved = $this->handoffClaims($call, $run->turn);
        $topics = $this->replyClaims->handoffs($resolved);

        return count($topics) === 1 && count($resolved) === 1 ? $this->handOff($call, $run, $topics[0]) : null;
    }

    /**
     * Řemeslník dostane nejvýš jednu otázku s tématem a slevou ({@see raise()}), klíčem tahu, takže po obnově druhá nevznikne.
     * Když totéž v místnosti už čeká ({@see TurnHandoff::waiting()}), nová otázka nevznikne: řemeslník
     * dostane jen zprávu, že se zákazník ozval znovu, a odkaz v kroku tahu zálohu odradí od obyčejného předání. Zákazník dostane
     * v obou případech šablonu předání od zálohy režimu ({@see TurnMode::fallBack()}).
     *
     * TODO(#216): až záloha zmizí, musí šablonu předání posílat samo tvrzení `handoff`.
     *
     * @param  array<string, mixed>  $topic
     */
    private function handOff(ToolCall $call, ToolRun $run, array $topic): ToolOutcome
    {
        $waiting = $this->handoff->waiting($run->turn, $topic);

        if ($waiting === null) {
            $this->raise($call, $run, $this->templateFollows($run->turn), $topic);

            return new ToolOutcome(ReplyCustomerTool::HANDED_OFF, endsTurn: true);
        }
        $known = $this->questions->waiting($call, $run, $waiting, ReplyCustomerTool::HANDED_OFF);

        return new ToolOutcome($known->text, $known->isError, proposalId: $known->proposalId, pendingQuestion: $known->pendingQuestion, endsTurn: true);
    }

    /**
     * Předání vedle jiných tvrzení: otázka ({@see raise()}) vznikne až s odpovědí, která prošla, nebo když tah končí
     * bez ní (šablona od zálohy). Při dalším pokusu ještě ne, model odpověď přepíše. Když odpověď prošla
     * a totéž už čeká, řemeslník dostane stejnou zprávu jako u samotného předání, pod vlastním klíčem:
     * klíč zprávy z volání patří zprávě o odeslané odpovědi. Bez odpovědi je to jedna karta s tématem,
     * zákazník dostal jen šablonu a řemeslník má vědět, o co šlo.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome  $reply
     * @param  array<string, mixed>  $topic
     */
    private function askAlongside(ToolCall $call, ToolRun $run, array|ToolOutcome $reply, array $topic): void
    {
        if ($reply instanceof ToolOutcome && ! $reply->endsTurn) {
            return;
        }
        $waiting = is_array($reply) ? $this->handoff->waiting($run->turn, $topic) : null;

        if ($waiting === null) {
            $this->raise($call, $run, $reply instanceof ToolOutcome && $this->templateFollows($run->turn), $topic);

            return;
        }
        $notice = $this->questions->waiting($call, new ToolRun($run->turn, TurnKey::question($run->idempotencyKey), $run->actor()), $waiting, ReplyCustomerTool::HANDED_OFF)->proposalId;

        if ($notice !== null && ! $this->journal->steps($run->turn)->hasProposal($notice)) {
            $this->journal->recordProposal($run->turn, $notice);
        }
    }

    /**
     * Otázka předání; když modulu druhu stačí otázka, kterou tah už položil, druhá karta nevznikne (#830).
     *
     * @param  array<string, mixed>  $topic
     */
    private function raise(ToolCall $call, ToolRun $run, bool $customerNotified, array $topic): void
    {
        if (! $this->replyClaims->questionSuffices($call) || ! $this->questions->askedIn($run->turn)) {
            $this->handoff->ask($run->turn, FallbackReason::NoCustomerReply, $customerNotified, [], $topic);
        }
    }

    /**
     * Tvrzení odpovědi, jen když některé umí předat; jinak se scénář kvůli předání nečte.
     *
     * @return list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>
     */
    private function handoffClaims(ToolCall $call, AssistantTurn $turn): array
    {
        return $this->replyClaims->offersHandoff($call) ? $this->replyClaims->of($call, $turn)[1] : [];
    }

    /** Proč volání nesmí ani ke kontrole (bez placeného volání modelu), nebo `null`. */
    private function refusal(AssistantTurn $turn): ?ToolOutcome
    {
        if ($this->attempts->exhausted($turn)) {
            return ToolOutcome::endingError(ReplyCustomerTool::NO_ATTEMPTS);
        }

        return $this->reachable($turn) ? null : ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
    }

    /**
     * Obnovený tah: volání výsledek už má a zpráva pod jeho klíčem není, takže neodešlo. Text, který
     * kontrola nebo odchozí zprávy zamítly, se znovu neověřuje ani neposílá; kolik pokusů zbývá, řekne
     * {@see ReplyAttempts::replayed()}. Zákazník má i tak nejvýš jednu zprávu.
     */
    private function notSent(ToolRun $run): ?ToolOutcome
    {
        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey) ? $this->attempts->replayed($run->turn) : null;
    }

    /** Dostane zákazník od zálohy šablonu předání? Záleží na zdroji tahu (navazující ji neposílá). */
    private function templateFollows(AssistantTurn $turn): bool
    {
        return $this->sources->of($turn)->templateOnFallback();
    }

    /** Smí text modelu do místnosti: má člověka a není v režimu „mluvím jen já“ (invariant §1.3). */
    private function reachable(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => RoomCustomer::reachable($turn->subjectId));
    }

    /**
     * Tvrzení, kontrakt zástupných míst a kontrolní volání; projde jen celé. Tvrzení bez opory a porušený
     * kontrakt jsou chyby kontraktu (kontrola neběží, nic neodejde), strop z brány a nález kontroly nález.
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function checked(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        $turn = $run->turn;
        [$script, $claims] = $this->replyClaims->of($call, $turn);
        $phrases = [];
        $supports = [];
        $facts = $this->facts->of($turn);
        $delivered = array_column($facts, 'kind');

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            // Tvrzení s `rests_on` platí jen v tahu, který ten podklad doopravdy dostal.
            if ($kind === null || $support === null || ! in_array($support['rests_on'] ?? null, [null, ...$delivered], true)) {
                $advice = $kind instanceof GuidesRetry ? CompanyContext::run($turn->companyId, fn () => $kind->retryAdvice($claim, $script)) : null;

                return $advice === null ? $this->unsupported($turn, $index + 1, $kind) : $this->attempts->malformed($turn, $advice);
            }
            $phrase = CompanyContext::run($turn->companyId, fn () => $kind->phrase($claim, $script));
            $phrases[] = $phrase;
            $supports[] = ['kind' => $kind->name(), ...$support, ...($phrase === null ? [] : ['phrase' => $phrase])];
        }
        if ($sends && $this->aboveGate($claims, $run)) {
            return $this->attempts->finding($turn, ReplyCustomerTool::NOT_SENT, 'Odpověď neodešla.');
        }
        $input = $call->input['text'] ?? null;
        $draft = is_string($input) ? $input : '';
        $text = new ClaimText($draft, $phrases);
        $violation = $text->violation();

        return $violation === null
            ? $this->afterCheck($turn, ['text' => $text->rendered(), 'draft' => $draft, 'claims' => ReplyClaims::claims($call)], $supports, $facts)
            : $this->attempts->malformed($turn, $violation);
    }

    /**
     * Tvrzení slibují víc, než brána pustila? Brána rozhodla nad svým snímkem scénáře; když položka
     * mezi bránou a nástrojem (i po obnově tahu) dostala oporu, rozhodnutí tříd rizika tvrzení teď
     * přesáhne strop verdiktu z brány a odpověď neodejde. Bez stropu platí nejpřísnější (fail-closed).
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $claims
     */
    private function aboveGate(array $claims, ToolRun $run): bool
    {
        $actor = $run->actor();
        $person = CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($run->turn->subjectId));
        $decision = $this->replyClaims->decision($claims, $actor, $person);

        return $decision !== null && ($actor->ceiling ?? VerdictCeiling::freeOnly())->refusal($decision) !== null;
    }

    /**
     * Tvrzení `$number` nemá oporu: druh rozhodne, jestli model dostane další pokus, nebo tah hned
     * skončí zálohou předání ({@see ClaimKind::endsTurnWithoutSupport()}).
     */
    private function unsupported(AssistantTurn $turn, int $number, ?ClaimKind $kind): ToolOutcome
    {
        if ($kind?->endsTurnWithoutSupport() === true) {
            return ToolOutcome::endingError("Tvrzení {$number} není ve scénáři, zákazník ho neuslyší. Nic neodešlo, věc převezme řemeslník.");
        }

        return $this->attempts->malformed($turn, "Tvrzení {$number} nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.", "Tvrzení {$number} nemá oporu.");
    }

    /**
     * Kontrola dostane text Báry se zástupnými místy, tvrzení ověřená kódem i s frázemi a podklady od kódu
     * ({@see CheckFacts}): posuzuje jen, co Bára napsala sama. Výtka Báru nevede k dalšímu tvrzení: na
     * otázku zákazníkovi žádné nepotřebuje (#854).
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $reply
     * @param  list<array<string, mixed>>  $supports
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function afterCheck(AssistantTurn $turn, array $reply, array $supports, array $facts): array|ToolOutcome
    {
        $findings = $this->check->findings($turn->companyId, CustomerReplyCheck::NAME, ['reply' => $reply['draft'], 'claims' => $supports, 'facts' => $facts]);

        if ($findings === []) {
            return $reply;
        }
        $reason = 'Odpověď neodešla, tohle v ní nemá oporu: '.implode('; ', $findings).'.';

        return $this->attempts->finding($turn, "{$reason} Vynech to a zavolej nástroj znovu (na otázku zákazníkovi tvrzení nepotřebuješ), nebo se na to zeptej řemeslníka.", $reason);
    }
}
