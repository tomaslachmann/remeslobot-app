<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Jobs\Job;
use App\Domain\Units\Unit;
use Illuminate\Support\Facades\DB;

/**
 * Faktura zakázky, kterou má dobropis z volání `propose_credit_note` opravit (#54, B2): jediná vystavená faktura
 * zakázky, nebo ta s číslem `document_number`. Co nejde, vrátí jako radu modelu: zakázka bez vystavené faktury,
 * faktura ještě v konceptu (opraví se přímo, dobropis netřeba), víc faktur. Model pozná položky, které opravuje,
 * z výpisu položek faktury ({@see self::lines()}); kód větu řemeslníka nevykládá (ADR 0041). Volá se ve firmě tahu.
 */
final class CreditNoteTarget
{
    public const string NOT_PROPOSED = 'Dobropis se nenavrhl: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_PROPOSED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, jejíž fakturu dobropis opravuje.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_INVOICE = self::NOT_PROPOSED.'zakázka nemá vystavenou fakturu, takže není co opravovat dobropisem.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DRAFT = self::NOT_PROPOSED.'faktura zakázky ještě není vystavená. Dobropis netřeba: řekni řemeslníkovi, ať ji opraví přímo v konceptu.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = self::NOT_PROPOSED.'zakázka má víc vystavených faktur: %s. Zeptej se řemeslníka, kterou opravuje, a pošli její document_number.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string LINES = 'Položky faktury %s: %s.%s Pošli propose_credit_note znovu s corrections podle toho, co řekl řemeslník: '
        .'line je číslo položky, quantity o kolik jednotek méně (text, třeba "1"), nebo amount sleva z položky v haléřích.';

    private const string CREDITED = ' K faktuře už jsou vystavené dobropisy na %s; víc, než na položce zbývá, opravit nejde.';

    /** Vystavená faktura zakázky z volání, nebo rada modelu. */
    public static function invoice(ToolCall $call): Document|ToolOutcome
    {
        $jobId = JobPerson::jobId($call);
        if ($jobId === null || ! Job::query()->whereKey($jobId)->exists()) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $invoices = Document::query()->where('job_id', $jobId)->where('doc_type', app(CreditNoteType::class)->corrects());
        $issued = array_values((clone $invoices)->where('state', Document::ISSUED)->orderBy('issued_at')->orderBy('number')->get()->all());
        if ($issued === []) {
            return ToolOutcome::error($invoices->where('state', Document::DRAFT)->exists() ? self::DRAFT : self::NO_INVOICE);
        }
        $number = $call->input['document_number'] ?? null;
        $numbered = array_values(array_filter($issued, fn (Document $invoice) => IssuedPayment::of($invoice)->documentNumber === $number));

        return match (true) {
            $numbered !== [] => $numbered[0],
            count($issued) === 1 && ($number === null || $number === '') => $issued[0],
            default => ToolOutcome::error(sprintf(self::WHICH, implode(', ', array_map(
                fn (Document $invoice) => sprintf('%s (%s)', IssuedPayment::of($invoice)->documentNumber, SpokenAmount::of(IssuedPayment::of($invoice)->payable)),
                $issued,
            )))),
        };
    }

    /** Výpis položek faktury pro model: číslo položky, název, množství a cena za jednotku; s dřívějšími dobropisy i jejich součet. */
    public static function lines(Document $invoice): ToolOutcome
    {
        $lines = DB::table('document_lines')->where('document_id', $invoice->id)->orderBy('position')->get(['position', 'name', 'quantity', 'unit', 'unit_price'])
            ->map(fn (object $line) => sprintf('%d. %s, %s %s × %s', $line->position, $line->name, self::quantity((string) $line->quantity), Unit::from($line->unit)->label(), SpokenAmount::of((int) $line->unit_price)))
            ->all();
        $credited = InvoiceCredits::credited([$invoice->id])[$invoice->id] ?? 0;

        return ToolOutcome::error(sprintf(
            self::LINES,
            IssuedPayment::of($invoice)->documentNumber,
            implode('; ', $lines),
            $credited === 0 ? '' : sprintf(self::CREDITED, SpokenAmount::of($credited)),
        ));
    }

    /** Koncept dobropisu k faktuře, který karta znovu použije, nebo `null`. */
    public static function draft(Document $invoice): ?Document
    {
        return Document::query()->where('original_document_id', $invoice->id)->where('state', Document::DRAFT)->orderBy('created_at')->first();
    }

    /** Množství z databáze (`8.000`) bez nul za čárkou. */
    private static function quantity(string $quantity): string
    {
        return str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
    }
}
