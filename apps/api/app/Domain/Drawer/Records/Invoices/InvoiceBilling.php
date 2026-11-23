<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use WeakMap;

/**
 * Stav úhrady faktur šuplíku (#52 část B2): pro všechny faktury, které dotaz vrátí, jedním dotazem
 * ({@see DocumentBilling::states()}), ne po řádcích. Číslo, částka a zbytek jsou z {@see IssuedPayment} a
 * {@see DocumentBilling}, nic se tu nepočítá znovu.
 */
final class InvoiceBilling
{
    /** @var WeakMap<Document, BillingState> */
    private WeakMap $states;

    public function __construct()
    {
        $this->states = new WeakMap;
    }

    /**
     * Ke každému načtení faktur dopočítá jejich stavy úhrady naráz.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public function attach(Builder $documents): Builder
    {
        return $documents->afterQuery(function (Collection $result): void {
            /** @var list<Document> $loaded */
            $loaded = array_values($result->all());
            $states = DocumentBilling::states($loaded, Company::current()->today());
            foreach ($loaded as $document) {
                $this->states[$document] = $states[$document->id];
            }
        });
    }

    /**
     * Zúží faktury na ty ve stavu `$state`. Stav je odvozený, ne sloupec, proto se spočítá nad fakturami firmy.
     * TODO(#119): u velkých firem přes SQL.
     *
     * @param  Builder<Document>  $documents
     */
    public function onlyIn(Builder $documents, BillingState $state): void
    {
        /** @var list<Document> $all */
        $all = array_values(Document::query()->where('state', Document::ISSUED)->where('doc_type', InvoiceType::NAME)->get()->all());
        $states = DocumentBilling::states($all, Company::current()->today());
        $documents->whereKey(array_keys(array_filter($states, fn (BillingState $billing) => $billing === $state)));
    }

    public function facts(Document $document): InvoiceFacts
    {
        $payment = IssuedPayment::of($document);

        return new InvoiceFacts(
            $payment->documentNumber,
            $payment->payable,
            DocumentBilling::outstanding($document),
            $payment->currency,
            $this->states[$document] ?? DocumentBilling::state($document, Company::current()->today()),
        );
    }
}
