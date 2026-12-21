<?php

namespace App\Http\Controllers\Calendar\Appointment;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Files\StoredFiles;
use App\Domain\Quotes\SentQuotes;
use App\Support\Time\LocalDate;

/** Doklady a fotky mají vazbu na zakázku, nikoli na konkrétní návštěvu. */
final class JobContext
{
    /** Poslední odeslaná verze nejnovější nabídky zakázky, nikdy rozpracovaný koncept. */
    public static function quote(string $jobId): ?string
    {
        $ids = SentQuotes::ofJob($jobId);

        return $ids === [] ? null : SentQuotes::latest($ids[array_key_last($ids)])?->spokenPayable();
    }

    /** @return array{photo_count: int, invoices: list<array{number: string, amount: string, paid: bool, last_payment_on: string|null}>} */
    public static function visit(string $jobId, LocalDate $today): array
    {
        $documents = array_values(array_filter(DocumentBilling::issuedForJobs([$jobId]), fn (Document $doc) => $doc->doc_type === InvoiceType::NAME));
        $issued = IssuedPayment::ofAll($documents);
        $states = DocumentBilling::states($documents, $today);
        $payments = Payment::whereReversed(Payment::query(), false)
            ->join('payment_allocations as allocation', 'allocation.payment_id', '=', 'payments.id')
            ->whereIn('allocation.document_id', array_keys($states))
            ->groupBy('allocation.document_id')->selectRaw('allocation.document_id, max(payments.paid_on) as last_paid')
            ->toBase()->pluck('last_paid', 'document_id');
        $invoices = [];
        foreach ($documents as $doc) {
            $payment = $issued[$doc->id];
            $last = $payments->get($doc->id);
            $invoices[] = [
                'number' => $payment->documentNumber,
                'amount' => SpokenAmount::of($payment->payable, $payment->currency),
                'paid' => $states[$doc->id] === BillingState::Paid,
                'last_payment_on' => is_string($last) ? $last : null,
            ];
        }

        return ['photo_count' => StoredFiles::jobImageCount($jobId), 'invoices' => $invoices];
    }
}
