<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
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
        return $this->refusal($run->turn) ?? $this->notSent($run) ?? $this->checked($call, $run, $sends);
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
    private function failed(AssistantTurn $turn, string $retry, ?string $reason = null): ToolOutcome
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
