<?php

namespace App\Domain\Documents\Billing;

use App\Domain\Company\Company;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;

/**
 * Nezaplacené faktury jednoho zákazníka: vystavené na jeho zakázky i přímo na něj ({@see CustomerDocuments}), na kterých
 * ještě něco zbývá zaplatit ({@see BillingState::isOpen()}). Volá se ve firmě z kontextu.
 */
final class UnpaidInvoices
{
    /** @return list<string> ID faktur od nejstarší */
    public static function idsOfCustomer(string $personId): array
    {
        $issued = array_values(CustomerDocuments::of(Document::query(), $personId)->where('state', Document::ISSUED)->orderBy('seal_no')->get()->all());
        $states = DocumentBilling::states($issued, Company::current()->today());

        return array_keys(array_filter($states, fn (BillingState $state): bool => $state->isOpen()));
    }

    /**
     * Tištěná čísla faktur `$ids` od nejstarší.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function numbers(array $ids): array
    {
        $invoices = array_values(Document::query()->whereIn('id', $ids)->orderBy('seal_no')->get()->all());

        return array_values(array_map(fn (IssuedPayment $payment): string => $payment->documentNumber, IssuedPayment::ofAll($invoices)));
    }
}
