<?php

namespace Tests\Support\Documents;

use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Quotes;
use UnexpectedValueException;

/**
 * Faktura z přijaté nabídky se slevou (#2563) pro testy dokladů: přijatá nabídka, koncept faktury z ní týmž zápisem,
 * jakým ho dělá nástroj `propose_invoice` s `quote_id` ({@see AcceptedQuoteLines} a {@see ReviseInvoiceDraft}),
 * a vystavení ze skutečného náhledu. Cestu přes nástroj samotný hlídá `ProposeInvoiceFromQuoteTest`.
 */
final class DiscountedInvoices
{
    /** Firma s údaji pro doklady, účtem a daným plátcovstvím a základem ceny. */
    public static function company(bool $vatPayer, string $basis = 'net'): Company
    {
        $company = GoldenDocuments::company($vatPayer);
        CompanyActions::run($company, new RunStatement('update companies set price_basis = ? where id = ?', [$basis, $company->id]));
        Issuing::bankAccount($company);

        return $company;
    }

    /** Nabídka s obsahem `$content` u zakázky `$job`, odeslaná a přijatá; vrátí její ID. */
    public static function acceptedQuote(Company $company, string $job, QuoteContent $content): string
    {
        $result = CompanyActions::run($company, new CreateQuote($job, $content));
        $quote = CompanyActions::string($result->data['quote_id'] ?? null, 'Nabídka nevznikla: '.$result->reason);
        Quotes::run($company, SendQuote::direct($quote, 1))->ok() || throw new UnexpectedValueException('Nabídka neodešla.');
        Quotes::setState($company, $quote, Quote::ACCEPTED);

        return $quote;
    }

    /** Koncept faktury zakázky nabídky `$quote` s položkami a slevami její přijaté verze; vrátí ID konceptu. */
    public static function draft(Company $company, string $quote): string
    {
        $job = Quotes::load($company, $quote)->job_id;
        $draft = CompanyActions::string(CompanyActions::run($company, new CreateDocumentDraft($job, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept nevznikl.');
        GoldenDocuments::billedBuyer($company, $draft);
        [$lines] = CompanyContext::run($company->id, fn () => AcceptedQuoteLines::of(Quotes::load($company, $quote)));
        $result = CompanyActions::run($company, new ReviseInvoiceDraft($draft, 1, $lines, $quote));
        $result->ok() || throw new UnexpectedValueException('Položky nabídky se do konceptu nezapsaly: '.$result->reason);

        return $draft;
    }

    /**
     * Úprava konceptu úplným seznamem položek, jak ji posílá nástroj i karta: bez klíčů řádků a bez slev.
     *
     * @param  Closure(list<DraftLine>): array<int, DraftLine>  $edit  nové položky z uložených
     */
    public static function revise(Company $company, string $draft, Closure $edit): Result
    {
        $stored = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($draft)));
        $sent = array_map(fn (DraftLine $line): DraftLine => $line->withKey(null), array_values($edit($stored)));

        return CompanyActions::run($company, new ReviseInvoiceDraft($draft, DocumentDrafts::load($company, $draft)->version, $sent));
    }

    /** Vystaví koncept `$draft` z jeho náhledu se způsobem platby `$method`; vrátí vystavenou fakturu. */
    public static function issue(Company $company, string $draft, PaymentMethod $method = PaymentMethod::Cashless): Document
    {
        $result = Issuing::run($company, Issuing::action($company, $draft, payment: Issuing::terms($company, $method)));
        $result->ok() || throw new UnexpectedValueException('Faktura se nevystavila: '.$result->reason);

        return DocumentDrafts::load($company, $draft);
    }

    /** Číslo `$nth`. faktury firmy v letošní řadě. */
    public static function number(Company $company, int $nth): string
    {
        return $company->today()->year.str_pad((string) $nth, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Řádky dokladu `$id` v pořadí: název, množství, cena za jednotku, původ a klíč řádku.
     *
     * @return list<array{string, string, int, string, int|null}>
     */
    public static function rows(Company $company, string $id): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')
            ->get(['name', 'quantity', 'unit_price', 'origin', 'line_key'])->map(fn (object $line) => array_values((array) $line))->all());
    }
}
