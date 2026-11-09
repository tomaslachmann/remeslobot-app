<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\ClaimText;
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
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): pokusy, místnost, tvrzení ověřená
 * scénářem, strop verdiktu z brány, kontrakt zástupných míst a kontrolní volání. Jediná cesta pro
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
        private GateDecisions $decisions,
        private ReplyClaims $replyClaims,
        private ClaimCheck $check,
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
        $reply = (count($topics) > 1 ? $this->failed($run->turn, ReplyCustomerTool::ONE_HANDOFF) : null)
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
        if ($this->failedCalls($turn) >= ReplyCustomerTool::MAX_FAILED_CALLS) {
            return ToolOutcome::endingError(ReplyCustomerTool::NO_ATTEMPTS);
        }

        return $this->reachable($turn) ? null : ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
    }

    /**
     * Obnovený tah: volání výsledek už má a zpráva pod jeho klíčem není, takže neodešlo. Text, který
     * kontrola nebo odchozí zprávy zamítly, se znovu neověřuje ani neposílá. Kroky důvod neukládají:
     * tah, který spadl hned po odmítnutí z odchozích zpráv, dostane stejně jako po nálezu další pokus;
     * zákazník má i tak nejvýš jednu zprávu.
     */
    private function notSent(ToolRun $run): ?ToolOutcome
    {
        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey) ? ToolOutcome::error(ReplyCustomerTool::NOT_SENT) : null;
    }

    /** Dostane zákazník od zálohy šablonu předání? Záleží na zdroji tahu (navazující ji neposílá). */
    private function templateFollows(AssistantTurn $turn): bool
    {
        return $this->sources->of($turn)->templateOnFallback();
    }

    /** Kolik pokusů tah spotřeboval, i neúspěšným návrhem karty (ten nástroj taky skládá). */
    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls(ReplyCustomerTool::NAME, $this->decisions);
    }

    /**
     * Neúspěšné volání: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen
     * `$reason`, bez výzvy, kterou by už nikdo neplnil.
     */
    private function failed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= ReplyCustomerTool::MAX_FAILED_CALLS
            ? ToolOutcome::endingError(trim(ReplyCustomerTool::NO_ATTEMPTS.' '.$reason))
            : ToolOutcome::error($retry);
    }

    /** Smí text modelu do místnosti: má člověka a není v režimu „mluvím jen já“ (invariant §1.3). */
    private function reachable(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => RoomCustomer::reachable($turn->subjectId));
    }

    /**
     * Tvrzení, kontrakt zástupných míst a kontrolní volání; projde jen celé.
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function checked(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        $turn = $run->turn;
        [$script, $claims] = $this->replyClaims->of($call, $turn);
        $phrases = [];
        $supports = [];
        $facts = CompanyContext::run($turn->companyId, fn (): array => $this->sources->of($turn)->checkFacts($turn));
        $delivered = array_column($facts, 'kind');

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            // Tvrzení s `rests_on` platí jen v tahu, který ten podklad doopravdy dostal.
            if ($kind === null || $support === null || ! in_array($support['rests_on'] ?? null, [null, ...$delivered], true)) {
                $advice = $kind instanceof GuidesRetry ? CompanyContext::run($turn->companyId, fn () => $kind->retryAdvice($claim, $script)) : null;

                return $advice === null ? $this->unsupported($turn, $index + 1, $kind) : $this->failed($turn, $advice);
            }
            $phrase = CompanyContext::run($turn->companyId, fn () => $kind->phrase($claim, $script));
            $phrases[] = $phrase;
            $supports[] = ['kind' => $kind->name(), ...$support, ...($phrase === null ? [] : ['phrase' => $phrase])];
        }
        if ($sends && $this->aboveGate($claims, $run)) {
            return $this->failed($turn, ReplyCustomerTool::NOT_SENT, 'Odpověď neodešla.');
        }
        $input = $call->input['text'] ?? null;
        $draft = is_string($input) ? $input : '';
        $text = new ClaimText($draft, $phrases);
        $violation = $text->violation();

        return $violation === null
            ? $this->afterCheck($turn, ['text' => $text->rendered(), 'draft' => $draft, 'claims' => ReplyClaims::claims($call)], $supports, $facts)
            : $this->failed($turn, $violation);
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

        return $this->failed($turn, "Tvrzení {$number} nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.", "Tvrzení {$number} nemá oporu.");
    }

    /**
     * Kontrola dostane k tvrzením i otázky řemeslníkovi, které tah doopravdy položil, co se v tahu stalo
     * u řemeslníka (#745) a podklady ze zdroje tahu: jazyk posoudí model, kód dodá fakta (rozhodnutí
     * manažera k #626, #731). Není to druh tvrzení, model je neposílá.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $reply
     * @param  list<array<string, mixed>>  $supports
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function afterCheck(AssistantTurn $turn, array $reply, array $supports, array $facts): array|ToolOutcome
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], $this->questions->askedContents($turn));
        $reached = array_map(fn (string $event) => ['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => $event]], $this->journal->steps($turn)->reachedTradesman());
        $findings = $this->check->findings($turn->companyId, $reply['text'], [...$supports, ...$questions, ...$reached, ...$facts]);

        if ($findings === []) {
            return $reply;
        }
        $reason = 'Odpověď neodešla, tohle v ní nemá tvrzení: '.implode('; ', $findings).'.';

        return $this->failed($turn, "{$reason} Přepiš ji bez toho a zavolej nástroj znovu, nebo se na to zeptej řemeslníka.", $reason);
    }
}
