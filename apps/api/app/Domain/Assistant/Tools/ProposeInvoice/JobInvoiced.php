<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;

/**
 * Co je na zakázce už vyfakturováno, jednou větou pro model u další faktury (#1506, UC-12 story #51; zakladatel
 * 27. 11. 2026: „Říct jednou větou“): počet vystavených faktur zakázky ({@see JobDocumentChoice::issued()}) a součet
 * jejich částek k úhradě ({@see IssuedPayment}). Jen informace z kódu, žádné varování ani otázka; dobropisy se
 * nepočítají. Zakázka bez vystavené faktury větu nemá. Volá se ve firmě tahu.
 */
final class JobInvoiced
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Na zakázce „%s“ je už vyfakturováno %s, vystavených faktur: %d. Řekni to řemeslníkovi jednou větou; na nic se neptej, další faktura na zakázku je v pořádku.';

    public static function sentence(Job $job): string
    {
        $invoices = array_map(IssuedPayment::of(...), JobDocumentChoice::issued($job->id, InvoiceType::NAME));
        if ($invoices === []) {
            return '';
        }
        $total = array_sum(array_map(fn (IssuedPayment $payment) => $payment->payable, $invoices));

        return sprintf(self::SAID, $job->title, SpokenAmount::of($total, $invoices[0]->currency), count($invoices));
    }
}
