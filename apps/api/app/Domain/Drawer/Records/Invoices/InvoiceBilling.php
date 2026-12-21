<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\ActiveAllocations;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\ExactAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Events\EventLog;
use App\Support\Time\IsoTimeRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use LogicException;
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

    /** @var WeakMap<Document, string> */
    private WeakMap $paidAt;

    public function __construct()
    {
        $this->balances = new WeakMap;
        $this->paidAt = new WeakMap;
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
            $times = self::paymentTimes($balances);
            foreach ($loaded as $document) {
                if (isset($times[$document->id])) {
                    $this->paidAt[$document] = $times[$document->id];
                }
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
            document: AppOnly::each([
                ...$facts->forApp($document->due_date),
                ...(isset($this->paidAt[$document]) ? ['paid_at' => $this->paidAt[$document]] : []),
            ]),
        );
    }

    /**
     * Poslední platná platba doplacené faktury, hromadně za stránku. Dobropis není platba:
     * pokud zůstatek klesl na nulu až pozdějším dobropisem, poslední splátka nebyla doplatkem.
     * Pořadí i při stejném čase určuje log, stejně jako v příběhu dokladu.
     *
     * @param  array<string, array{state: BillingState, outstanding: int}>  $balances
     * @return array<string, string>
     */
    private static function paymentTimes(array $balances): array
    {
        $ids = array_keys(array_filter($balances, fn ($balance) => $balance['state'] === BillingState::Paid));
        if ($ids === []) {
            return [];
        }
        $log = app(EventLog::class);
        $pairs = [];
        foreach (ActiveAllocations::query()->whereIn('a.document_id', $ids)->get(['a.payment_id', 'a.document_id']) as $allocation) {
            if (is_string($allocation->payment_id) && is_string($allocation->document_id)) {
                $pairs[] = [$allocation->payment_id, $allocation->document_id];
            }
        }
        $events = $log->latestOf(PaymentRecorded::class, array_values(array_unique(array_column($pairs, 0))));
        $last = [];
        foreach ($pairs as [$paymentId, $documentId]) {
            $event = $events[$paymentId] ?? null;
            if ($event !== null && isset($balances[$documentId]) && $event->seq > ($last[$documentId]->seq ?? 0)) {
                $last[$documentId] = $event;
            }
        }
        if ($last === []) {
            return [];
        }
        $credits = Document::query()->whereIn('original_document_id', array_keys($last))->where('state', Document::ISSUED)->get();
        $issued = $log->latestOf(DocumentIssued::class, array_values(array_filter($credits->modelKeys(), is_string(...))));
        $later = [];
        foreach ($credits as $credit) {
            $id = $credit->original_document_id;
            if ($id !== null && isset($last[$id], $issued[$credit->id]) && $issued[$credit->id]->seq > $last[$id]->seq) {
                $amount = $credit->totals['payable'] ?? null;
                $later[$id][] = is_int($amount) ? $amount : throw new LogicException('Vystavený dobropis nemá částku k úhradě.');
            }
        }
        $times = [];
        foreach ($last as $id => $payment) {
            try {
                $corrections = ExactAmount::sum($later[$id] ?? []);
            } catch (Rejection $overflow) {
                throw new LogicException('Dobropisy přesáhly rozsah částky.', previous: $overflow);
            }
            if ($balances[$id]['outstanding'] <= $corrections) {
                $times[$id] = IsoTimeRange::instantIn($payment->occurredAt, Company::current()->timezone);
            }
        }

        return $times;
    }

    /** @return array{state: BillingState, outstanding: int} */
    private function balance(Document $document): array
    {
        return $this->balances[$document] ?? DocumentBilling::balances([$document], Company::current()->today())[$document->id];
    }
}
