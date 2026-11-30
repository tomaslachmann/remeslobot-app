<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Faktura zakázky, kterou má dobropis z volání `propose_credit_note` opravit (#54, B2): jediná vystavená faktura
 * zakázky, nebo ta s číslem `document_number` ({@see JobDocumentChoice}). Co nejde, vrátí jako radu modelu: zakázka
 * bez vystavené faktury, faktura ještě v konceptu (opraví se přímo, dobropis netřeba), víc faktur, neznámé číslo.
 * Model pozná položky, které opravuje, z výpisu ({@see InvoiceLines}); kód větu řemeslníka nevykládá (ADR 0041).
 * Volá se ve firmě tahu.
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final class CreditNoteTarget
{
    public const string NOT_PROPOSED = 'Dobropis se nenavrhl: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_PROPOSED.'zakázku s tímhle job_id ve firmě nenajdu. Najdi ji přes search_records a pošli job_id zakázky, jejíž fakturu dobropis opravuje.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_INVOICE = self::NOT_PROPOSED.'zakázka nemá vystavenou fakturu, takže není co opravovat dobropisem.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DRAFT = self::NOT_PROPOSED.'faktura zakázky ještě není vystavená. Dobropis netřeba: řekni řemeslníkovi, ať ji opraví přímo v konceptu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_PROPOSED.'zakázka má víc vystavených faktur: %s. Zeptej se řemeslníka, kterou opravuje, a pošli její document_number.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string UNKNOWN = self::NOT_PROPOSED.'faktura %s u zakázky není, vystavené jsou: %s. Zeptej se řemeslníka, kterou opravuje.';

    /** Vystavená faktura zakázky z volání, nebo rada modelu. */
    public static function invoice(ToolCall $call, AssistantTurn $turn): Document|ToolOutcome
    {
        $jobId = JobPerson::knownJobId($call, $turn);
        if ($jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $type = app(CreditNoteType::class)->corrects();
        $issued = JobDocumentChoice::issued($jobId, $type);
        if ($issued === []) {
            return ToolOutcome::error(Document::query()->where('job_id', $jobId)->where('doc_type', $type)->where('state', Document::DRAFT)->exists() ? self::DRAFT : self::NO_INVOICE);
        }
        $number = $call->input['document_number'] ?? null;
        $listed = implode(', ', array_map(fn (Document $invoice) => sprintf('%s (%s)', IssuedPayment::of($invoice)->documentNumber, SpokenAmount::of(IssuedPayment::of($invoice)->payable)), $issued));

        return JobDocumentChoice::pick($issued, $number) ?? ToolOutcome::error(JobDocumentChoice::named($number)
            ? sprintf(self::UNKNOWN, is_scalar($number) ? (string) $number : '?', $listed)
            : sprintf(self::WHICH, $listed));
    }

    /**
     * Koncept dobropisu k faktuře, který karta znovu použije, nebo `null`. Koncept po odmítnuté kartě zůstává a další
     * návrh ho použije; nejvýš jeden na fakturu.
     *
     * TODO(#292): přihrádka Doklady má koncepty opravných dokladů bez čekající karty skrýt, nebo nabídnout smazání.
     */
    public static function draft(Document $invoice): ?Document
    {
        return Document::query()->where('original_document_id', $invoice->id)->where('state', Document::DRAFT)->orderBy('created_at')->first();
    }

    /**
     * Opravy karet dobropisu, které na koncept faktury čekají na subjektu tahu ({@see CommandCards::pending()}).
     *
     * @return list<list<Correction>>
     */
    public static function waiting(Document $invoice, SubjectRef $subject): array
    {
        $draft = self::draft($invoice);
        if ($draft === null) {
            return [];
        }

        return array_values(CommandCards::pending($subject, IssueCreditNoteCommand::NAME, ['document_id' => [$draft->id]])
            ->map(function (Proposal $card): array {
                try {
                    return Corrections::from(data_get($card->payload, 'command.input.corrections'), 'invalid_correction');
                } catch (Rejection) {
                    return [];
                }
            })->filter()->values()->all());
    }
}
