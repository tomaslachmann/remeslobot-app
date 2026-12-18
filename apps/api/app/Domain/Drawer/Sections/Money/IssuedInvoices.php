<?php

namespace App\Domain\Drawer\Sections\Money;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Drawer\Records\Invoices\InvoiceBilling;
use App\Support\Time\LocalDate;

/**
 * Vystavené faktury firmy ({@see InvoiceBilling::issued()}) se stavem úhrady a zbytkem z jednoho čtení alokací a dobropisů
 * ({@see DocumentBilling::balances()}), takže stav a zbytek jedné faktury nikdy nejsou každý z jiné chvíle.
 * Dobropis do přihrádky jako řádek nepatří: vlastní úhradu nemá a jeho částka sníží zbytek faktury. Čte ve firmě
 * z `CompanyContext::run()` volajícího. TODO(#119): u velkých firem stav přes SQL; dnes se čtou všechny vystavené
 * faktury firmy (dlaždice i kdo dluží), platební údaje k nim naráz ({@see IssuedPayment::ofAll()}).
 */
final readonly class IssuedInvoices
{
    /**
     * @param  list<Document>  $documents  od nejstarší pečeti
     * @param  array<string, array{state: BillingState, outstanding: int}>  $balances  ID faktury => stav a zbytek v haléřích
     */
    private function __construct(public array $documents, public array $balances) {}

    /** Všechny vystavené faktury, nebo jen ty vystavené ve dnech `$from` až `$to` včetně, ke dni `$today` firmy. */
    public static function of(LocalDate $today, ?LocalDate $from = null, ?LocalDate $to = null): self
    {
        $query = InvoiceBilling::issued();
        if ($from !== null && $to !== null) {
            $query->whereBetween('issue_date', [(string) $from, (string) $to]);
        }
        $documents = array_values($query->orderBy('seal_no')->get()->all());

        return new self($documents, DocumentBilling::balances($documents, $today));
    }

    /**
     * Faktury ve stavu `$state`.
     *
     * @return list<Document>
     */
    public function in(BillingState $state): array
    {
        return array_values(array_filter($this->documents, fn (Document $document) => $this->balances[$document->id]['state'] === $state));
    }

    /**
     * Otevřené faktury (k úhradě nebo po splatnosti, {@see BillingState::isOpen()}).
     *
     * @return list<Document>
     */
    public function open(): array
    {
        return array_values(array_filter($this->documents, fn (Document $document) => $this->balances[$document->id]['state']->isOpen()));
    }

    /**
     * Kolik firmě dlužní: součet zbytků všech otevřených faktur v haléřích s DPH (jedna definice dluhu pro dlaždici
     * přihrádky Peníze a pro další místa, kde se dluh ukazuje).
     *
     * @throws Rejection když se součet nevejde do `bigint` ({@see ExactAmount::sum()})
     */
    public function owed(): int
    {
        return ExactAmount::sum(array_map(fn (Document $document) => $this->outstanding($document), $this->open()));
    }

    /** Zbývá zaplatit na faktuře `$document` v haléřích. */
    public function outstanding(Document $document): int
    {
        return $this->balances[$document->id]['outstanding'];
    }

    public function state(Document $document): BillingState
    {
        return $this->balances[$document->id]['state'];
    }
}
