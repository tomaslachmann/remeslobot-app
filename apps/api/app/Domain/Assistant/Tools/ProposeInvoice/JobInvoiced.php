<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Documents\CreditNotes\InvoiceCredits;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;

/**
 * Co je na zakázce už vyfakturováno, jednou větou pro model u další faktury (#1506, UC-12 story #51; zakladatel
 * 27. 11. 2026: „Říct jednou větou“). Částka je čistá: vystavené faktury zakázky ({@see JobDocumentChoice::issued()},
 * {@see IssuedPayment}) minus dobropisy k nim ({@see InvoiceCredits::credited()}); počet je počet vystavených faktur
 * (rozhodnutí orchestrátora k review #1658 S5). Jen informace z kódu, žádné varování ani otázka. Zakázka bez vystavené
 * faktury větu nemá. Volá se ve firmě tahu.
 */
final class JobInvoiced
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Na zakázce „%s“ je už vyfakturováno %s po dobropisech, vystavených faktur: %d. Řekni to řemeslníkovi jednou větou; na nic se neptej, další faktura na zakázku je v pořádku.';

    /**
     * Věta o vyfakturovaném, nebo prázdný text. Doklad `$except` se nepočítá: obnovený tah po vystavení karty tak řekne
     * totéž, co původní tah.
     */
    public static function sentence(Job $job, ?string $except = null): string
    {
        $invoices = array_values(array_filter(JobDocumentChoice::issued($job->id, InvoiceType::NAME), fn (Document $invoice) => $invoice->id !== $except));
        if ($invoices === []) {
            return '';
        }
        $payments = array_map(IssuedPayment::of(...), $invoices);
        try {
            $credited = InvoiceCredits::credited(array_map(fn (Document $invoice) => $invoice->id, $invoices));
            $net = ExactAmount::sum([...array_map(fn (IssuedPayment $payment) => $payment->payable, $payments), ...array_values($credited)]);
        } catch (Rejection) {
            // Součet mimo `bigint`: karta už stojí, věta je jen informace, tak se vynechá.
            return '';
        }

        return sprintf(self::SAID, $job->title, SpokenAmount::of($net, $payments[0]->currency), count($invoices));
    }
}
