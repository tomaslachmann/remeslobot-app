<?php

namespace App\Domain\Documents\Types\Invoice;

use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Time\LocalDate;

/**
 * Platební podmínky, které zákazník dostal naposledy (#1513): způsob platby a lhůta splatnosti poslední vystavené
 * faktury na kteroukoli jeho zakázku nebo na něj bez zakázky ({@see CustomerDocuments}). Dobropis se nepočítá
 * (jiný typ dokladu). Lhůta je den splatnosti minus den vystavení ze zapečetěného dokladu, takže ji nikdo nepočítá
 * z řeči. Čte ve firmě z kontextu volajícího.
 */
final class CustomerPaymentTerms
{
    private const int SECONDS_PER_DAY = 86400;

    /** @return array{method: PaymentMethod, due_days: int}|null `null`, když zákazník vystavenou fakturu nemá */
    public static function lastInvoice(string $customerId): ?array
    {
        $invoice = CustomerDocuments::of(Document::query(), $customerId)->where('doc_type', InvoiceType::NAME)
            ->where('state', Document::ISSUED)->orderByDesc('seal_no')->first();
        $method = $invoice?->payment_method === null ? null : PaymentMethod::tryFrom($invoice->payment_method);
        if ($invoice === null || $method === null || $invoice->issue_date === null || $invoice->due_date === null) {
            return null;
        }
        $days = LocalDate::fromString($invoice->due_date)->utcMidnight() - LocalDate::fromString($invoice->issue_date)->utcMidnight();

        return ['method' => $method, 'due_days' => intdiv($days, self::SECONDS_PER_DAY)];
    }
}
