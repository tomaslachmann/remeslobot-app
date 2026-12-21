<?php

namespace App\Domain\Appointments\Calendar\Detail;

use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Files\StoredFiles;
use App\Support\Time\LocalDate;

/**
 * Co detail proběhlé návštěvy ukáže o její zakázce (#605, návrh 7f): vystavené faktury s číslem, částkou a dnem
 * poslední platby a počet fotek. Doklady i fotky patří zakázce, ne konkrétní návštěvě, takže vícedenní práce i dvě
 * návštěvy téže zakázky ukážou totéž. Pevný počet dotazů bez ohledu na počet faktur. Ve firmě z kontextu (RLS).
 *
 * @phpstan-type VisitInvoice array{address: string, number: string, payable: string, paid: bool, paid_on: string|null}
 */
final class VisitFacts
{
    /** @return array{photo_count: int, invoices: list<VisitInvoice>} */
    public static function ofJob(string $jobId, LocalDate $today): array
    {
        $documents = array_values(array_filter(DocumentBilling::issuedForJobs([$jobId]), fn (Document $document) => $document->doc_type === InvoiceType::NAME));
        $issued = IssuedPayment::ofAll($documents);
        $states = DocumentBilling::states($documents, $today);
        $paidOn = self::lastPaymentDays(array_keys($issued));

        return [
            'photo_count' => StoredFiles::jobImageCount($jobId),
            'invoices' => array_map(fn (Document $document) => [
                'address' => (new RecordAddress(InvoicesRecordKind::NAME, $document->id))->toString(),
                'number' => $issued[$document->id]->documentNumber,
                'payable' => SpokenAmount::of($issued[$document->id]->payable, $issued[$document->id]->currency),
                'paid' => $states[$document->id] === BillingState::Paid,
                // Den zaplacení jen u zaplacené faktury: u částečné platby faktura zaplacená není.
                'paid_on' => $states[$document->id] === BillingState::Paid ? ($paidOn[$document->id] ?? null) : null,
            ], $documents),
        ];
    }

    /**
     * Den poslední platné platby každého dokladu ({@see ActiveAllocations}: stornovaná se nepočítá) jedním dotazem.
     *
     * @param  list<string>  $documentIds
     * @return array<string, string> ID dokladu => `Y-m-d`
     */
    private static function lastPaymentDays(array $documentIds): array
    {
        if ($documentIds === []) {
            return [];
        }
        $days = [];
        foreach (ActiveAllocations::query()->whereIn('a.document_id', $documentIds)->groupBy('a.document_id')
            ->selectRaw('a.document_id, max(p.paid_on) as paid_on')->get() as $row) {
            if (is_string($row->document_id) && is_string($row->paid_on)) {
                $days[$row->document_id] = $row->paid_on;
            }
        }

        return $days;
    }
}
