<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): pokusy, místnost, tvrzení ověřená
 * scénářem, strop verdiktu z brány, kontrakt zástupných míst a kontrolní volání. Jediná cesta pro
 * odpověď, která odejde hned, i pro odpověď na kartu schválení (#630): řemeslník schvaluje text, který
 * prošel stejnou kontrolou. Nic neposílá ani nezakládá; vrátí hotovou odpověď, nebo výsledek pro model.
 * Hotová odpověď je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí),
 * `draft` (text modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení, jak je poslal model).
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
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
        $reply = $this->refusal($run->turn) ?? $this->notSent($run) ?? $this->checked($call, $run, $sends);
        $this->askAlongside($call, $run, $reply);

        return $reply;
    }

    /**
     * Věc necháváme na řemeslníkovi a nic jiného zákazníkovi neříkáme (#629): řeší se před složením
     * odpovědi, text modelu nikam nejde, kontrola ani místnost „mluvím jen já“ se ho netýkají. `null` =
     * odpověď pokračuje. Víc předání v jedné odpovědi by řemeslníkovi něco zamlčelo, proto je model opraví.
     */
    public function handedOff(ToolCall $call, ToolRun $run): ?ToolOutcome
    {
        $resolved = $this->handoffClaims($call, $run->turn);
        $topics = $this->replyClaims->handoffs($resolved);

        if (count($topics) > 1) {
            return $this->failed($run->turn, ReplyCustomerTool::ONE_HANDOFF);
        }

        return $topics === [] || count($resolved) > 1 ? null : $this->handOff($call, $run, $topics[0]);
    }

    /**
     * Řemeslník dostane jednu otázku s tématem a slevou, klíčem tahu, takže po obnově druhá nevznikne.
     * Když totéž téma v místnosti už čeká, nová otázka nevznikne: řemeslník dostane jen zprávu, že se
     * zákazník ozval znovu, a odkaz v kroku tahu zálohu odradí od obyčejného předání. Zákazník dostane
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
            $this->handoff->ask($run->turn, FallbackReason::NoCustomerReply, true, [], $topic);

            return new ToolOutcome(ReplyCustomerTool::HANDED_OFF, endsTurn: true);
        }
        $known = $this->questions->waiting($call, $run, $waiting, ReplyCustomerTool::HANDED_OFF);

        return new ToolOutcome($known->text, $known->isError, proposalId: $known->proposalId, pendingQuestion: $known->pendingQuestion, endsTurn: true);
    }

    /**
     * Předání vedle jiných tvrzení: otázka vznikne až s odpovědí, která prošla, nebo když tah končí
     * bez ní (šablona od zálohy). Při dalším pokusu ještě ne, model odpověď přepíše. Když totéž téma
     * už čeká, řemeslník se o zákazníkovi dozví z odpovědi samotné.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome  $reply
     */
    private function askAlongside(ToolCall $call, ToolRun $run, array|ToolOutcome $reply): void
    {
        if ($reply instanceof ToolOutcome && ! $reply->endsTurn) {
            return;
        }
        $topic = $this->replyClaims->handoffs($this->handoffClaims($call, $run->turn))[0] ?? null;

        if ($topic !== null && $this->handoff->waiting($run->turn, $topic) === null) {
            $this->handoff->ask($run->turn, FallbackReason::NoCustomerReply, $reply instanceof ToolOutcome, [], $topic);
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

    /** Kolik pokusů tah spotřeboval, i neúspěšným návrhem karty (ten nástroj taky skládá). */
    private function failedCalls(AssistantTurn $turn): int
    {
        return $this->journal->steps($turn)->failedCalls(ReplyCustomerTool::NAME, $this->decisions);
    }

    /**
     * Neúspěšné volání: s dalším pokusem dostane model `$retry`. Bez něj tah končí a výsledek nese jen
     * `$reason`, bez výzvy, kterou by už nikdo neplnil.
     */
    public function failed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
    {
        return $this->failedCalls($turn) + 1 >= ReplyCustomerTool::MAX_FAILED_CALLS
            ? ToolOutcome::endingError(trim(ReplyCustomerTool::NO_ATTEMPTS.' '.$reason))
            : ToolOutcome::error($retry);
    }

    /** Smí text modelu do místnosti: má člověka a není v režimu „mluvím jen já“ (invariant §1.3). */
    private function reachable(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, function () use ($turn): bool {
            $personId = RoomCustomer::of($turn->subjectId);

            return $personId !== null && Person::query()->findOrFail($personId)->reply_mode !== ReplyMode::Silent;
        });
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

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            if ($kind === null || $support === null) {
                return $this->unsupported($turn, $index + 1, $kind);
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
            ? $this->afterCheck($turn, ['text' => $text->rendered(), 'draft' => $draft, 'claims' => ReplyClaims::claims($call)], $supports)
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
     * Kontrola dostane k tvrzením i otázky řemeslníkovi, které tah doopravdy položil: jazyk posoudí
     * model, kód dodá fakta (rozhodnutí manažera k #626). Není to druh tvrzení, model je neposílá.
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $reply
     * @param  list<array<string, mixed>>  $supports
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function afterCheck(AssistantTurn $turn, array $reply, array $supports): array|ToolOutcome
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], $this->questions->askedContents($turn));
        $findings = $this->check->findings($turn->companyId, $reply['text'], [...$supports, ...$questions]);

        if ($findings === []) {
            return $reply;
        }
        $reason = 'Odpověď neodešla, tohle v ní nemá tvrzení: '.implode('; ', $findings).'.';

        return $this->failed($turn, "{$reason} Přepiš ji bez toho a zavolej nástroj znovu, nebo se na to zeptej řemeslníka.", $reason);
    }
}
