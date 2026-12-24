<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\DocumentTypes;
use LogicException;

/**
 * Které zakázky mají platnou fakturu. Fakturu, kterou celou pokryly dobropisy, řemeslník stornoval a zakázku ještě
 * musí vyfakturovat znovu; stav úhrady ({@see DocumentBilling}) o ní přitom říká „uhrazeno“, protože z ní nic nezbývá.
 */
final class InvoicedJobs
{
    /**
     * Zakázky z `$jobIds` bez vystavené faktury, nebo jen s celými dobropisovanými, v pořadí vstupu. Volá se ve firmě
     * z kontextu.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    public static function without(array $jobIds): array
    {
        $types = app(DocumentTypes::class);
        $invoices = array_filter(DocumentBilling::issuedForJobs($jobIds), fn (Document $document): bool => $types->get($document->doc_type)->corrects() === null);
        try {
            $credited = InvoiceCredits::credited(array_values(array_map(fn (Document $invoice): string => $invoice->id, $invoices)));
        } catch (Rejection $overflow) {
            throw new LogicException('Dobropisy dokladu přesáhly rozsah částky.', previous: $overflow);
        }
        $valid = array_filter($invoices, fn (Document $invoice): bool => ! isset($credited[$invoice->id]) || self::payable($invoice) + $credited[$invoice->id] > 0);

        return array_values(array_diff($jobIds, array_map(fn (Document $invoice): string => (string) $invoice->job_id, $valid)));
    }

    /** Zapečetěná částka k úhradě vystavené faktury v haléřích. */
    private static function payable(Document $invoice): int
    {
        $payable = $invoice->totals['payable'] ?? null;

        return is_int($payable) ? $payable : throw new LogicException('Vystavený doklad nemá zapečetěnou částku k úhradě.');
    }
}
