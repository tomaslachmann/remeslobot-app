<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Measure;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use App\Domain\People\PersonSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `invoices` (#52 část B2, první díl #850): vystavené faktury se stavem úhrady, aby Bára věděla, co
 * zákazník dluží, a platbu „Novák zaplatil“ zapsala k dokladu, o kterém ví. Hledá se podle jména zákazníka
 * zakázky; filtruje se podle zákazníka a zakázky (zakázky dokladu) a stavu úhrady. Stav i zbytek jsou odvozené
 * ({@see InvoiceBilling}), nikdy zapsané; kolik kdo dluží sečte kód mírou `amount_due` (`get_total`), ne model.
 *
 * Finance vidí jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“): členovi i Hlídači registr čtení
 * odmítne s důvodem ({@see OwnerOnly}); `excluded()` je pojistka. TODO(#850): hledání číslem dokladu a odběratelem
 * ze snímku (dnes zákazníkem zakázky, řazené od nejnovější, ne podle shody), filtry období vystavení a splatnosti,
 * dobropisy, zálohy a platby jako druhy, `read` s pečetí a platebními údaji, kontrola věty Báry v rozhovoru po
 * přečtení faktury bez `get_total` (`DrawerSearchMode::unchecked()`, `TotalsCheck::summed()`). TODO(#297): doklad
 * anonymizovaného člověka vyřadit, až bude sloupec. TODO(#596): člen s právem na peníze.
 *
 * @implements RecordKind<Document>
 */
final readonly class InvoicesRecordKind implements OwnerOnly, RecordKind
{
    public const string NAME = 'invoices';

    public const string AMOUNT_DUE = 'amount_due';

    private const string BILLING = 'billing_state';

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
            FilterSchema::PERSON => FilterSchema::reference('Zákazník zakázky, jejíž faktury chceš.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž faktury chceš.'),
            self::BILLING => FilterSchema::oneOf(
                [BillingState::Payable->value, BillingState::Overdue->value, BillingState::Paid->value],
                'Stav úhrady: payable k úhradě, overdue po splatnosti, paid uhrazená.',
            ),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return $this->billing->attach(Document::query()->where('state', Document::ISSUED)->where('doc_type', InvoiceType::NAME));
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        // Doklad nemá vlastní text k hledání; hledá se jménem zákazníka zakázky.
        $records->whereIn('job_id', Job::query()->whereHas('customer', fn (Builder $people) => $text->apply($people, PersonSearch::COLUMNS))->select('id'));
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
        $customer = Job::query()->whereKey($document->job_id)->value('customer_person_id');

        return [
            'address' => $address->toString(),
            'number' => $facts->number,
            'type' => $document->doc_type,
            'buyer' => $facts->buyer,
            'issue_date' => $document->issue_date,
            'due_date' => $document->due_date,
            'payable_hellers' => $facts->payable,
            'outstanding_hellers' => $facts->outstanding,
            'currency' => $facts->currency,
            'billing_state' => $facts->state->value,
            'job' => (new RecordAddress(JobsRecordKind::NAME, $document->job_id))->toString(),
            'customer' => is_string($customer) ? (new RecordAddress(PeopleRecordKind::NAME, $customer))->toString() : null,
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
        $person = $query->personId();
        if ($person !== null) {
            $records->whereIn('job_id', Job::query()->where('customer_person_id', $person)->select('id'));
        }
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $records->where('job_id', $job);
        }
        $state = $query->filter(self::BILLING);
        if (is_string($state)) {
            $this->billing->onlyIn($records, BillingState::from($state));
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
