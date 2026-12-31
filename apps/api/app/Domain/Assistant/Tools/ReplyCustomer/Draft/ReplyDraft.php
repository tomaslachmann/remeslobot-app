<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\CheckVerdict;
use App\Domain\Assistant\Outgoing\CustomerReply\CustomerReplyChannel;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\ReplyCustomer\Handoff\ReplyHandoff;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): místnost, návrh sdíleným jádrem textu zákazníkovi
 * ({@see CheckedText}: tvrzení ověřená scénářem, strop verdiktu z brány, kontrakt zástupných míst) a verdikt švem
 * odchozího textu ({@see OutgoingText}, kanál {@see CustomerReplyChannel}: kontrola, pokusy, obnova). Jediná cesta pro
 * odpověď, která odejde hned, i pro odpověď na kartu schválení (#630): řemeslník schvaluje text, který
 * prošel stejnou kontrolou. Nic neposílá; předání vedle odpovědi a víc předání v jedné odpovědi řeší
 * s {@see ReplyHandoff} ({@see compose()}). Vrátí hotovou odpověď, nebo výsledek pro model.
 * Hotová odpověď je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí),
 * `draft` (text modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení, jak je poslal model).
 * Odpověď, kterou kontrola zastavila a kanál k ní má zálohu ({@see CustomerReplyChannel::fallback()}, #2380), nese navíc
 * `found`, co v ní kontrola našla: ta samostatně neodejde, jen na kartu.
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
 */
final readonly class ReplyDraft
{
    public function __construct(
        private CheckedText $text,
        private ReplyHandoff $handoff,
        private CustomerOutbox $outbox,
        private ChannelWish $wish,
        private CheckFacts $facts,
    ) {}

    /**
     * Odpověď po kontrole, nebo proč neprošla (s dalším pokusem, nebo s koncem tahu). `$sends` = odpověď
     * odejde hned a nesmí slibovat víc, než pustila brána; na kartu jde odpověď pod stropem „navrhni“,
     * nic neposílá a schválí ji řemeslník. Kanál na přání mimo nabídku místnosti je formální neúspěch s důvodem (#1593).
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>, found?: CheckVerdict}|ToolOutcome
     */
    public function compose(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        $topics = $this->handoff->topics($call, $run->turn);
        $wish = ChannelWish::of($call) === null ? null
            : $this->wish->refusal($call, CompanyContext::run($run->turn->companyId, fn () => $this->outbox->offer($run->turn->subjectId)), ReplyCustomerTool::OTHER_CHANNEL);
        $reply = match (true) {
            count($topics) > 1 => $this->judged($run, new Malformed(ReplyCustomerTool::ONE_HANDOFF)),
            $wish !== null => $this->judged($run, new Malformed($wish)),
            default => $this->refusal($run->turn, $sends) ?? $this->judged($run, fn () => $this->text->of($call, $run, new CheckedTextScope($run->turn->subjectId, $sends, facts: $this->facts->performed($run->turn))), keepsStopped: $topics === []),
        };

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
     * Verdikt švu nad formální chybou, nebo nad návrhem, který se složí, jen když volání má pokus a není přehrávané.
     * Zastavený návrh, ke kterému má kanál zálohu, vrátí i s nálezem, jen když `$keepsStopped`: odpověď, která něco nechává na
     * řemeslníkovi, jde dál jen otázkou předání (na jednu zprávu jedna karta, #1990).
     *
     * @param  Malformed|Closure(): (Draft|Malformed|ToolOutcome)  $draft
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>, found?: CheckVerdict}|ToolOutcome
     */
    private function judged(ToolRun $run, Malformed|Closure $draft, bool $keepsStopped = false): array|ToolOutcome
    {
        $composed = null;
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get(CustomerReplyChannel::NAME), $run, $draft instanceof Malformed ? $draft : function () use ($draft, &$composed): Draft|Malformed|ToolOutcome {
            return $composed = $draft();
        });
        if ($verdict->draft !== null) {
            return self::reply($verdict->draft);
        }

        return $keepsStopped && $verdict->fallback !== null && $verdict->found !== null && $composed instanceof Draft
            ? [...self::reply($composed), 'found' => $verdict->found]
            : $verdict->outcome();
    }

    /** @return array{text: string, draft: string, claims: list<array<string, mixed>>} */
    private static function reply(Draft $draft): array
    {
        return ['text' => $draft->text, 'draft' => $draft->written, 'claims' => $draft->claims];
    }
}
