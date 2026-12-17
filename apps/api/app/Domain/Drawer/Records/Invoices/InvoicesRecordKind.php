<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\CustomerPortal\Page\PortalDocument;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\Payment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\AppOnly;
use App\Domain\Drawer\Records\Documents\DocumentFilter;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\Payments\PaymentsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Druh záznamu `invoices` (#52 část B2, #850): vystavené faktury se stavem úhrady, aby Bára věděla, co
 * zákazník dluží, a platbu „Novák zaplatil“ zapsala k dokladu, o kterém ví. Hledá se podle jména zákazníka
 * dokladu, odběratele ze snímku a čísla faktury ({@see DocumentFilter::matching()}); filtruje se podle zákazníka,
 * zakázky, stavu úhrady a období vystavení a splatnosti. Stav i zbytek jsou odvozené ({@see InvoiceBilling}), nikdy
 * zapsané; kolik kdo dluží sečte kód mírou `amount_due` (`get_total`), ne model. Částky jdou modelu ve tvaru
 * k vyslovení ({@see SpokenAmount}, #2059): k úhradě s větou o dani (chybí, když o dani nejde říct pravdivou větu),
 * zbytek bez ní.
 *
 * Finance vidí jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“): členovi i Hlídači registr čtení
 * odmítne s důvodem ({@see OwnerOnly}); `excluded()` je pojistka. Druh se sčítá, proto tah, který fakturu přečetl,
 * jde přes kontrolu částek i bez `get_total` (`MeasuredReads`, #850). TODO(#1516): hledání řadí od nejnovější, ne
 * podle shody. TODO(#297): doklad s omezením zpracování a doklad anonymizovaného člověka vyřadit, až budou sloupce.
 * TODO(#596): člen s právem na peníze.
 *
 * @implements RecordKind<Document>
 */
final readonly class InvoicesRecordKind implements OwnerOnly, RecordKind
{
    public const string NAME = 'invoices';

    public const string AMOUNT_DUE = 'amount_due';

    private const string BILLING = 'billing_state';

    private const string DUE_FROM = 'due_from';

    private const string DUE_TO = 'due_to';

    public function __construct(private InvoiceBilling $billing) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'documents';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník, jehož faktury chceš (i bez zakázky).'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž faktury chceš.'),
            self::BILLING => FilterSchema::oneOf(
                [BillingState::Payable->value, BillingState::Overdue->value, BillingState::Paid->value],
                'Stav úhrady: payable k úhradě, overdue po splatnosti, paid uhrazená.',
            ),
            ...FilterSchema::period('Den vystavení faktury'),
            self::DUE_FROM => FilterSchema::date('Splatnost faktury: od tohoto dne včetně.'),
            self::DUE_TO => FilterSchema::date('Splatnost faktury: do tohoto dne včetně.'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return $this->billing->attach(Document::query()->where('state', Document::ISSUED)->where('doc_type', InvoiceType::NAME));
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        DocumentFilter::matching($records, $text);
        $found = $this->filtered($records, $query)->orderByDesc('issued_at')->orderByDesc('id');

        return $query->top($found, fn (Document $document) => $this->row($document));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Document $document) => $this->row($document), 'issued_at');
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $document = $records->find($address->id);
        if ($document === null) {
            return null;
        }
        $facts = $this->billing->facts($document);

        return [
            'address' => $address->toString(),
            'number' => $facts->number,
            'type' => $document->doc_type,
            'buyer' => $facts->buyer,
            'issue_date' => $document->issue_date,
            'due_date' => $document->due_date,
            ...SpokenAmount::payableField($document->totals ?? [], $facts->currency),
            'outstanding' => SpokenAmount::of($facts->outstanding, $facts->currency),
            'billing_state' => $facts->state->value,
            'job' => $document->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $document->job_id))->toString(),
            'customer' => (new RecordAddress(PeopleRecordKind::NAME, DocumentCustomer::of($document)))->toString(),
            'payments' => array_map(fn (string $id) => (new RecordAddress(PaymentsRecordKind::NAME, $id))->toString(), $this->paymentsOf($document)),
            'seal' => $document->seal_hash,
            'app' => new AppOnly($this->forApp($document, $facts)),
        ];
    }

    /**
     * Platby zapsané k faktuře, i stornované (druh `payments` je ukáže se stavem), od nejstarší.
     *
     * @return list<string>
     */
    private function paymentsOf(Document $document): array
    {
        /** @var list<string> $ids */
        $ids = Payment::query()->whereIn('id', Payment::idsAllocatedTo(Document::query()->whereKey($document->id)))
            ->orderBy('paid_on')->orderBy('id')->pluck('id')->all();

        return $ids;
    }

    /**
     * Hlavička detailu pro aplikaci (#2066): částky v haléřích, jak je kreslí (model je dostává ve tvaru k vyslovení),
     * a plátcovství dodavatele ze snímku dokladu (vystavený doklad ho má vždy, jako u {@see PortalDocument}).
     * `outstanding_hellers` je u přeplatku záporné (zaplacená faktura opravená dobropisem), nic se nevynuluje.
     *
     * @return array{payable_hellers: int, outstanding_hellers: int, currency: string, vat_payer: bool}
     */
    private function forApp(Document $document, InvoiceFacts $facts): array
    {
        $vatPayer = $document->supplier_snapshot['vat_payer'] ?? null;
        if (! is_bool($vatPayer)) {
            throw new LogicException('Snímek dodavatele nemá údaj o plátci DPH.');
        }

        return [
            'payable_hellers' => $facts->payable,
            'outstanding_hellers' => $facts->outstanding,
            'currency' => $facts->currency,
            'vat_payer' => $vatPayer,
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [new Measure(
            self::AMOUNT_DUE,
            'Kolik zbývá zaplatit na fakturách (po odečtení plateb), třeba kolik dluží jeden zákazník.',
            fn (Builder $records, RecordQuery $query) => $this->amountsDue($records, $query),
        )];
    }

    /**
     * Zbytky faktur z dotazu, které odpovídají filtrům (`$records` je zdroj tohoto druhu za pevnou hranicí).
     *
     * @param  Builder<Model>  $records
     * @return list<int>
     */
    private function amountsDue(Builder $records, RecordQuery $query): array
    {
        /** @var Builder<Document> $records */
        return array_values($this->filtered($records, $query)->get()->map(fn (Document $document) => $this->billing->outstanding($document))->all());
    }

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádný doklad, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    /**
     * @param  Builder<Document>  $records
     * @return Builder<Document>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        DocumentFilter::apply($records, $query);
        $state = $query->filter(self::BILLING);
        if (is_string($state)) {
            $this->billing->onlyIn($records, BillingState::from($state));
        }
        // Den vystavení i splatnost jsou dny bez času (`Y-m-d`); meze obou období převede sdílené {@see RecordQuery::period()},
        // `$until` je už začátek dne po konci.
        $timezone = Company::current()->timezone;
        foreach ([[FilterSchema::FROM, FilterSchema::TO, 'issue_date'], [self::DUE_FROM, self::DUE_TO, 'due_date']] as [$fromField, $toField, $column]) {
            [$from, $until] = $query->period($timezone, $fromField, $toField);
            if ($from !== null) {
                $records->where($column, '>=', $from->setTimezone($timezone->name)->toDateString());
            }
            if ($until !== null) {
                $records->where($column, '<', $until->setTimezone($timezone->name)->toDateString());
            }
        }

        return $records;
    }

    /** „Faktura 2026000001“, pod ní odběratel, částka, zbytek a splatnost („Jan Novák, 2 375 Kč, zbývá 1 375 Kč, splatnost 2026-12-07“). */
    private function row(Document $document): RecordRow
    {
        $facts = $this->billing->facts($document);

        return new RecordRow(
            new RecordAddress(self::NAME, $document->id),
            'Faktura '.$facts->number,
            $facts->summary($document->due_date),
            $document->issued_at?->toImmutable()->setTimezone(Company::current()->timezone->name),
            $facts->state->value,
        );
    }
}
