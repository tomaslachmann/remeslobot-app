<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;

/**
 * Faktura z přijaté nabídky přes `propose_invoice` s `quote_id` (#1539, UC-7 story #47): jiný zdroj položek téhož
 * nástroje, ne jiná cesta. Zakázka faktury je zakázka nabídky a položky jsou položky verze, kterou zákazník přijal
 * ({@see AcceptedQuoteLines}), s cenami i slevami z verze (#2563); model je nepřepisuje, proto s `quote_id` nesmí poslat `lines`. Dál
 * jde všechno jako u faktury z věty: čekající koncept zakázky se použije, položky zapíše `ReviseInvoiceDraft` a kartu
 * založí `InvoiceCards` (#1160). Vícepráce Bára přidá potom úpravou konceptu s `invoice_id` (úplný seznam, #1509).
 * Zakázka nebo zákazník poslaní spolu s `quote_id` musí nabídku určovat taky ({@see InvoiceDraftTarget::named()}).
 * Volá se ve firmě tahu (cizí nabídku skryje RLS).
 */
final readonly class QuoteInvoice
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_FOUND = InvoiceJob::NOT_PROPOSED.'nabídku s tímhle quote_id ve firmě nenajdu. Vezmi quote_id z accepted_quotes v záznamu zakázky (get_record), nebo pošli položky v lines.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string EXCLUSIVE = InvoiceJob::NOT_PROPOSED.'s quote_id pošli lines null, invoice_id null a without_job false: položky i zakázku vezme nástroj z nabídky. Položky navíc přidáš potom úpravou konceptu s jeho invoice_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string MISMATCH = InvoiceJob::NOT_PROPOSED.'nabídka s tímhle quote_id nepatří zakázce ani zákazníkovi, které posíláš v job_id, name nebo person_id. Pošli quote_id bez nich, nebo se řemeslníka zeptej, kterou nabídku myslí.';

    /** Za odmítnutím z {@see AcceptedQuoteLines}. TODO(#746): změna textu pro model bez evalu. */
    public const string USE_LINES = ' Když chce řemeslník fakturu i tak, pošli položky v lines, jak je řekne.';

    /** Za odmítnutím položek nabídky kontrolou konceptu (review #2032 L3). TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_TRANSFERABLE = ' Položky přijaté nabídky se do faktury převzít nedají, s tímhle quote_id to znovu nezkoušej.'.self::USE_LINES;

    /** Věta do výsledku: odkud jsou položky. TODO(#746): změna textu pro model bez evalu. */
    public const string SENTENCE = ' Položky jsou z verze nabídky, kterou zákazník přijal, i s jejími cenami.';

    /** Za {@see self::SENTENCE}, když přijatá verze má slevu (#2563): faktura ji nese jako nabídka. TODO(#746): změna textu pro model bez evalu. */
    public const string DISCOUNTS = ' Faktura nese i slevu z nabídky: %s. Řádky slevy dopočítá nástroj, mezi položky je neposílej.';

    /** Bez položek, ale zakázka přijatou nabídku má: čím fakturu poslat a co už je vyfakturováno ({@see JobInvoiced::fact()}). TODO(#746): změna textu pro model bez evalu. */
    public const string ACCEPTED = InvoiceJob::NOT_PROPOSED.'nepřišly položky ani quote_id. Zákazník ale k zakázce přijal nabídku, quote_id: %s.%s '
        .'Má-li faktura být podle ní, pošli propose_invoice znovu s jejím quote_id a s lines null, položky i ceny se vezmou z ní; je-li jich víc a není jasné, kterou řemeslník myslí, zeptej se ho. Jinak pošli lines se všemi položkami.';

    /**
     * @param  non-empty-list<DraftLine>  $lines
     * @param  list<AppliedDiscount>  $discounts  slevy přijaté verze, jak je řemeslník řekl
     */
    private function __construct(public Job $job, public array $lines, public array $discounts) {}

    /** Věta do výsledku: odkud jsou položky a jakou slevu faktura z nabídky nese. */
    public function sentence(): string
    {
        $spoken = DraftLines::spokenDiscounts($this->discounts, $this->lines);

        return self::SENTENCE.($spoken === [] ? '' : sprintf(self::DISCOUNTS, implode(', ', $spoken)));
    }

    /** Zakázka a položky z `quote_id`, `null` bez něj, jinak výsledek pro model, proč nic nevzniklo. */
    public static function of(ToolCall $call, AssistantTurn $turn): self|ToolOutcome|null
    {
        $given = $call->input['quote_id'] ?? null;
        if (! is_string($given) || trim($given) === '') {
            return null;
        }
        $quoteId = QuoteJob::quoteIdOf($call);
        $quote = $quoteId === null ? null : Quote::query()->find($quoteId);
        $invoiceId = $call->input['invoice_id'] ?? null;
        if (($call->input['lines'] ?? null) !== null || (is_string($invoiceId) && trim($invoiceId) !== '') || ($call->input['without_job'] ?? false) === true) {
            return ToolOutcome::error(self::EXCLUSIVE);
        }
        if ($quote === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        $job = Job::query()->findOrFail($quote->job_id);
        $mismatch = InvoiceDraftTarget::named($call, $turn, $job->id, $job->customer_person_id, self::MISMATCH);
        if ($mismatch !== null) {
            return $mismatch;
        }
        try {
            [$lines, $discounts] = AcceptedQuoteLines::of($quote);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(InvoiceJob::NOT_PROPOSED.$rejection->getMessage().self::USE_LINES);
        }
        try {
            // Tatáž kontrola jako úprava konceptu (`SaidInvoiceLines`), ať koncept nevznikne z položek, které neprojdou:
            // třeba firma od nabídky začala nebo přestala být plátcem (review #2032 L3).
            $prices = CompanyPrices::current([]);
            DraftLines::priced($lines, $prices, $prices->taxableDate, PaymentMethod::Cashless, $discounts);
        } catch (Rejection $rejection) {
            $line = $rejection->data['line'] ?? null;

            return ToolOutcome::error(InvoiceJob::NOT_PROPOSED.(is_int($line) ? "položka {$line}: " : '').$rejection->getMessage().self::NOT_TRANSFERABLE);
        }

        return new self($job, $lines, $discounts);
    }

    /** Co poslat, když volání nemá položky ani nabídku a čekající koncept není nebo je prázdný: přijaté nabídky zakázky, jinak položky. */
    public static function missingLines(Job|Person $owner): ToolOutcome
    {
        $accepted = $owner instanceof Job ? array_keys(SentQuotes::acceptedOfJob($owner->id)) : [];
        if (! $owner instanceof Job || $accepted === []) {
            return ToolOutcome::error(ProposeInvoiceTool::LINES_REQUIRED);
        }

        // Vystavit fakturu může hned dohoda a vrátit to nejde: dřívější fakturu má Bára znát, než nabídku pošle.
        return ToolOutcome::error(sprintf(self::ACCEPTED, implode(', ', $accepted), JobInvoiced::fact($owner)));
    }

    /** Zákazník zakázky nabídky z `quote_id` pro bránu (`TurnTool::person()`), nebo `null` bez nabídky. */
    public static function customerOf(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(QuoteJob::quoteIdOf($call), $turn);
    }
}
