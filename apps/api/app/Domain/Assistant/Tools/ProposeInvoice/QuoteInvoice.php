<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Quote;

/**
 * Faktura z přijaté nabídky přes `propose_invoice` s `quote_id` (#1539, UC-7 story #47): jiný zdroj položek téhož
 * nástroje, ne jiná cesta. Zakázka faktury je zakázka nabídky a položky jsou položky verze, kterou zákazník přijal
 * ({@see AcceptedQuoteLines}), s cenami z verze; model je nepřepisuje, proto s `quote_id` nesmí poslat `lines`. Dál
 * jde všechno jako u faktury z věty: čekající koncept zakázky se použije, položky zapíše `ReviseInvoiceDraft` a kartu
 * založí `InvoiceCards` (#1160). Vícepráce Bára přidá potom úpravou konceptu s `invoice_id` (úplný seznam, #1509).
 * Zakázka nebo zákazník poslaní spolu s `quote_id` musí nabídku určovat taky ({@see InvoiceDraftTarget::named()}).
 * Volá se ve firmě tahu (cizí nabídku skryje RLS).
 */
final readonly class QuoteInvoice
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_FOUND = InvoiceJob::NOT_PROPOSED.'nabídku s tímhle quote_id ve firmě nenajdu. Vezmi quote_id z get_job_details, nebo pošli položky v lines.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EXCLUSIVE = InvoiceJob::NOT_PROPOSED.'s quote_id pošli lines null, invoice_id null a without_job false: položky i zakázku vezme nástroj z nabídky. Položky navíc přidáš potom úpravou konceptu s jeho invoice_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string MISMATCH = InvoiceJob::NOT_PROPOSED.'nabídka s tímhle quote_id nepatří zakázce ani zákazníkovi, které posíláš v job_id, name nebo person_id. Pošli quote_id bez nich, nebo se řemeslníka zeptej, kterou nabídku myslí.';

    /** Za odmítnutím z {@see AcceptedQuoteLines}. TODO(#746): změna textu pro model bez evalu. */
    public const string USE_LINES = ' Když chce řemeslník fakturu i tak, pošli položky v lines, jak je řekne.';

    /** Věta do výsledku: odkud jsou položky. TODO(#746): změna textu pro model bez evalu. */
    public const string SENTENCE = ' Položky jsou z verze nabídky, kterou zákazník přijal, i s jejími cenami.';

    /** @param  non-empty-list<DraftLine>  $lines */
    private function __construct(public Job $job, public array $lines) {}

    /** Zakázka a položky z `quote_id`, `null` bez něj, jinak výsledek pro model, proč nic nevzniklo. */
    public static function of(ToolCall $call, AssistantTurn $turn): self|ToolOutcome|null
    {
        $given = $call->input['quote_id'] ?? null;
        if (! is_string($given) || trim($given) === '') {
            return null;
        }
        $invoiceId = $call->input['invoice_id'] ?? null;
        if (($call->input['lines'] ?? null) !== null || (is_string($invoiceId) && trim($invoiceId) !== '') || ($call->input['without_job'] ?? false) === true) {
            return ToolOutcome::error(self::EXCLUSIVE);
        }
        $quoteId = QuoteJob::quoteIdOf($call);
        $quote = $quoteId === null ? null : Quote::query()->find($quoteId);
        if ($quote === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        $job = Job::query()->findOrFail($quote->job_id);
        if (! InvoiceDraftTarget::named($call, $turn, $job->id, $job->customer_person_id, self::MISMATCH)) {
            return ToolOutcome::error(self::MISMATCH);
        }
        try {
            return new self($job, AcceptedQuoteLines::of($quote));
        } catch (Rejection $rejection) {
            return ToolOutcome::error(InvoiceJob::NOT_PROPOSED.$rejection->getMessage().self::USE_LINES);
        }
    }

    /** Zákazník zakázky nabídky z `quote_id` pro bránu (`TurnTool::person()`), nebo `null` bez nabídky. */
    public static function customerOf(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(QuoteJob::quoteIdOf($call), $turn);
    }
}
