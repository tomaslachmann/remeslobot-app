<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\DocumentTypes;

/**
 * Co je na zakázce už vyfakturováno, jak to dostane model: částky k úhradě vystavených faktur ({@see IssuedPayment})
 * minus dobropisy k nim ({@see InvoiceCredits::credited()}) a počet vystavených faktur (rozhodnutí orchestrátora
 * k review #1658 S5). Jediná definice pro čtení zakázky i nástroj faktury. Volá se ve firmě zakázky.
 */
final class JobInvoicedNet
{
    /**
     * `null` bez vystavené faktury. Doklad `$except` se nepočítá.
     *
     * @return array{after_credit_notes: string, issued_invoices: int}|null
     */
    public static function of(string $jobId, ?string $except = null): ?array
    {
        $types = app(DocumentTypes::class);
        $invoices = array_values(array_filter(DocumentBilling::issuedForJobs([$jobId]), fn (Document $document): bool => $document->id !== $except && $types->get($document->doc_type)->corrects() === null));
        if ($invoices === []) {
            return null;
        }
        $payments = array_values(IssuedPayment::ofAll($invoices));
        try {
            $credited = InvoiceCredits::credited(array_map(fn (Document $invoice): string => $invoice->id, $invoices));
            $net = ExactAmount::sum([...array_map(fn (IssuedPayment $payment): int => $payment->payable, $payments), ...array_values($credited)]);
        } catch (Rejection) {
            // Součet mimo `bigint`: je to jen informace, tak se vynechá.
            return null;
        }

        return ['after_credit_notes' => SpokenAmount::of($net, $payments[0]->currency), 'issued_invoices' => count($invoices)];
    }
}
