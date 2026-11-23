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
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\PersonSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `invoices` (#52 část B2, první díl #850): vystavené faktury se stavem úhrady, aby Bára věděla, co
 * zákazník dluží, a platbu „Novák zaplatil“ zapsala k dokladu, o kterém ví. Hledá se podle jména zákazníka;
 * filtruje se podle člověka, zakázky a stavu úhrady. Stav úhrady je odvozený ({@see InvoiceBilling}), nikdy zapsaný.
 *
 * Finance vidí jen vlastník (zakladatel 9. 11. 2026: „Finance jen majitel“): členovi pevná hranice vyřadí všechny
 * doklady, stejně jako `get_total` a paměť o penězích. TODO(#297): doklad s omezením zpracování vyřadit, až bude
 * sloupec. TODO(#850): dobropisy a zálohy, platby jako druh, míry pro `get_total` a kontrola věty Báry po přečtení
 * záznamu s částkou (`DrawerSearchMode::unchecked()`). TODO(#596): člen s právem na peníze.
 *
 * @implements RecordKind<Document>
 */
final readonly class InvoicesRecordKind implements RecordKind
{
    public const string NAME = 'invoices';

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
            FilterSchema::PERSON => FilterSchema::reference('Zákazník, jehož faktury chceš.'),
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
        $records->whereHas('customer', fn (Builder $people) => $text->apply($people, PersonSearch::COLUMNS));
        $found = $this->filtered($records, $query)->orderByDesc('issued_at')->orderByDesc('id');

        return $query->top($found, fn (Document $document) => $this->row($document));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (Document $document) => $this->row($document));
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
            'issue_date' => $document->issue_date,
            'due_date' => $document->due_date,
            'payable_hellers' => $facts->payable,
            'outstanding_hellers' => $facts->outstanding,
            'currency' => $facts->currency,
            'billing_state' => $facts->state->value,
            'job' => (new RecordAddress(JobsRecordKind::NAME, $document->job_id))->toString(),
            'customer' => $document->customer === null ? null : (new RecordAddress(PeopleRecordKind::NAME, $document->customer->id))->toString(),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    /** Členovi firmy žádný doklad: finance jen majitel. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereRaw('false');
    }

    /**
     * @param  Builder<Document>  $records
     * @return Builder<Document>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            $records->whereHas('customer', fn (Builder $customer) => $customer->whereKey($person));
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

    /** „Faktura 2026000001“, pod ní částka, zbytek a splatnost („2 375 Kč, zbývá 1 375 Kč, splatnost 2026-12-07“). */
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
