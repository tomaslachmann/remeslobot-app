<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Handoff\ReplyHandoff;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): pokusy ({@see ReplyAttempts}), místnost, tvrzení
 * ověřená scénářem, strop verdiktu z brány, kontrakt zástupných míst a kontrolní volání. Jediná cesta pro
 * odpověď, která odejde hned, i pro odpověď na kartu schválení (#630): řemeslník schvaluje text, který
 * prošel stejnou kontrolou. Nic neposílá; předání vedle odpovědi a víc předání v jedné odpovědi řeší
 * s {@see ReplyHandoff} ({@see compose()}). Vrátí hotovou odpověď, nebo výsledek pro model.
 * Hotová odpověď je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí),
 * `draft` (text modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení, jak je poslal model).
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
 */
final readonly class ReplyDraft
{
    public function __construct(
        private TurnJournal $journal,
        private ReplyAttempts $attempts,
        private ReplyClaims $replyClaims,
        private ClaimCheck $check,
        private CheckFacts $facts,
        private ReplyHandoff $handoff,
        private CustomerOutbox $outbox,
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
        $topics = $this->handoff->topics($call, $run->turn);
        $reply = (count($topics) > 1 ? $this->attempts->malformed($run->turn, ReplyCustomerTool::ONE_HANDOFF) : null)
            ?? $this->refusal($run->turn, $sends) ?? $this->notSent($run) ?? $this->checked($call, $run, $sends);

        if (count($topics) === 1) {
            $this->handoff->alongside($call, $run, $reply, $topics[0]);
        }

        return $reply;
    }

    /**
     * Proč volání nesmí ani ke kontrole (bez placeného volání modelu), nebo `null`. Odpověď, která odejde
     * hned, potřebuje zákazníka, kterému Bára smí psát; odpověď na kartu jen člověka v místnosti: v režimu
     * „mluvím jen já“ ji schvaluje řemeslník (#1071). Místnost bez člověka potřebuje, kudy odepsat (#478).
     */
    private function refusal(AssistantTurn $turn, bool $sends): ?ToolOutcome
    {
        return $this->reachable($turn, $sends) ? null : ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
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

    /**
     * Smí text modelu do místnosti: má člověka, a když odpověď odejde hned, není v režimu „mluvím jen já“
     * (invariant §1.3). Tam ji brána pošle na kartu (`SilentCustomerStep`); kdyby se režim zapnul mezi bránou
     * a nástrojem, odpověď neodejde a nezaplatí kontrolu. Místnost bez člověka v režimu není: text do ní smí,
     * když má kudy odepsat (#478, zakladatel: „Zeptá se, pak navrhne“), jinak jede záloha.
     */
    private function reachable(AssistantTurn $turn, bool $sends): bool
    {
        return CompanyContext::run($turn->companyId, fn (): bool => RoomCustomer::of($turn->subjectId) === null
            ? $this->outbox->answersUnknown($turn->subjectId)
            : ! $sends || RoomCustomer::reachable($turn->subjectId));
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
            // Tvrzení s `rests_on` platí jen v tahu, který ten druh podkladu doopravdy dostal. Konkrétní věc z tahu
            // (třeba termín, který Bára v tahu potvrdila) hlídá schopnost druhu `HappenedInTurn` už v `ReplyClaims`.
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
     * Kontrola dostane text Báry se zástupnými místy, tvrzení ověřená kódem i s frázemi, podklady od kódu
     * ({@see CheckFacts}) a zprávy zákazníka (#1208): posuzuje jen, co Bára napsala sama. Výtka Báru nevede k dalšímu tvrzení: na
     * otázku zákazníkovi žádné nepotřebuje (#854).
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $reply
     * @param  list<array<string, mixed>>  $supports
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function afterCheck(AssistantTurn $turn, array $reply, array $supports, array $facts): array|ToolOutcome
    {
        $findings = $this->check->findings($turn->companyId, CustomerReplyCheck::NAME, ['reply' => $reply['draft'], 'claims' => $supports, 'facts' => $facts, 'customer_said' => $this->facts->customerSaid($turn)]);

        if ($findings === []) {
            return $reply;
        }
        $reason = 'Odpověď neodešla, tohle v ní nemá oporu: '.implode('; ', $findings).'.';

        return $this->attempts->finding($turn, "{$reason} Vynech to a zavolej nástroj znovu (na otázku zákazníkovi tvrzení nepotřebuješ), nebo se na to zeptej řemeslníka.", $reason);
    }
}
