<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Draft;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\ReplyCustomer\Handoff\ReplyHandoff;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Složení a kontrola odpovědi `reply_customer` (návrh §2.2): pokusy ({@see ReplyAttempts}), místnost, a pak
 * sdílené jádro textu po kontrole ({@see CheckedText}: tvrzení ověřená scénářem, strop verdiktu z brány,
 * kontrakt zástupných míst a kontrolní volání). Jediná cesta pro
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
    /** Jak jádro textu po kontrole říká odpovědi, která neprošla ({@see CheckedTextScope::$unsent}). */
    private const string UNSENT = 'Odpověď neodešla';

    public function __construct(
        private TurnJournal $journal,
        private ReplyAttempts $attempts,
        private CheckedText $text,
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
     * Text po kontrole sdíleným jádrem ({@see CheckedText}): do místnosti subjektu tahu, kontrolou odpovědi
     * zákazníkovi a s pokusy odpovědi.
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function checked(ToolCall $call, ToolRun $run, bool $sends): array|ToolOutcome
    {
        return $this->text->of($call, $run, new CheckedTextScope($run->turn->subjectId, CustomerReplyCheck::NAME, $this->attempts, $sends, self::UNSENT));
    }
}
