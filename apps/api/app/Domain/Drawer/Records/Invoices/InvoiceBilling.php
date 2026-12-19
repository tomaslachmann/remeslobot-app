<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use WeakMap;

/**
 * Stav úhrady a zbytek faktur šuplíku (#52 část B2): pro všechny faktury, které dotaz vrátí, jedním čtením alokací
 * ({@see DocumentBilling::balances()}), ne po řádcích. Číslo a částka jsou z {@see IssuedPayment}; nic se tu
 * nepočítá znovu.
 */
final class InvoiceBilling
{
    /** @var WeakMap<Document, array{state: BillingState, outstanding: int}> */
    private WeakMap $balances;

    public function __construct()
    {
        $this->balances = new WeakMap;
    }

    /**
     * Vystavené faktury firmy, které mají vlastní úhradu: jediná definice té množiny pro druh `invoices` i přihrádku
     * Peníze. Dobropis do ní nepatří, jeho částka sníží zbytek opravované faktury.
     *
     * @return Builder<Document>
     */
    public static function issued(): Builder
    {
        return Document::query()->where('state', Document::ISSUED)->where('doc_type', InvoiceType::NAME);
    }

    /**
     * Ke každému načtení faktur dopočítá jejich stavy a zbytky naráz.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public function attach(Builder $documents): Builder
    {
        return $documents->afterQuery(function (Collection $result): void {
            /** @var list<Document> $loaded */
            $loaded = array_values($result->all());
            $balances = DocumentBilling::balances($loaded, Company::current()->today());
            foreach ($loaded as $document) {
                $this->balances[$document] = $balances[$document->id];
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
        $all = array_values(self::issued()->get()->all());
        $balances = DocumentBilling::balances($all, Company::current()->today());
        $documents->whereKey(array_keys(array_filter($balances, fn (array $balance) => $balance['state'] === $state)));
    }

    /** Zbývá zaplatit na faktuře načtené přes {@see attach()}, v haléřích. */
    public function outstanding(Document $document): int
    {
        return $this->balance($document)['outstanding'];
    }

    /** TODO(#119): `IssuedPayment::of()` čte rok řady a měnu po řádcích (nejvýš stránka). */
    public function facts(Document $document): InvoiceFacts
    {
        $payment = IssuedPayment::of($document);
        $balance = $this->balance($document);
        $buyer = $document->buyer_snapshot['name'] ?? null;

        return new InvoiceFacts($payment->documentNumber, is_string($buyer) ? $buyer : null, $payment->payable, $balance['outstanding'], $payment->currency, $balance['state']);
    }

    /**
     * „Faktura 2026000001“, pod ní odběratel, částka, zbytek a splatnost; aplikace dostane větu a splatnost zvlášť
     * (#2066). Jediná definice řádku faktury pro druh `invoices` i pohled „Vše“.
     */
    public function row(Document $document): RecordRow
    {
        $facts = $this->facts($document);

        return new RecordRow(
            new RecordAddress(InvoicesRecordKind::NAME, $document->id),
            'Faktura '.$facts->number,
            $facts->summary($document->due_date),
            $document->issued_at?->toImmutable()->setTimezone(Company::current()->timezone->name),
            $facts->state->value,
            document: AppOnly::each($facts->forApp($document->due_date)),
        );
    }

    /** @return array{state: BillingState, outstanding: int} */
    private function balance(Document $document): array
    {
        return $this->balances[$document] ?? DocumentBilling::balances([$document], Company::current()->today())[$document->id];
    }
}
