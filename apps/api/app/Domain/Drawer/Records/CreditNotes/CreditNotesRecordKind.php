<?php

namespace App\Domain\Drawer\Records\CreditNotes;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Documents\Document;
use App\Domain\Documents\Lines\DocumentLines;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobFilter;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\OwnerOnly;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh záznamu `credit_notes` (#850): vystavené dobropisy (opravné doklady k faktuře). Samostatný druh vedle
 * {@see InvoicesRecordKind}, ne druh dokladu jeho filtrem: faktura má stav úhrady, zbytek a součet `amount_due`, které
 * dobropis nemá (jeho částka je záporná a snižuje zbytek faktury, ne sám se platí), a rozšíření by měnilo zdroj,
 * řádek i míry faktur. Oba druhy jsou jeden agregát `Document` rozlišený `doc_type`.
 *
 * Číslo a částka jsou z {@see IssuedPayment}, položky a součty z uloženého dokladu; nic se nepočítá znovu. Hledá se
 * podle jména zákazníka zakázky, filtruje se podle zákazníka a zakázky ({@see JobFilter}). Doklady jen vlastník
 * (zakladatel 9. 11. 2026: „Finance jen majitel“, {@see OwnerOnly}); `excluded()` je pojistka.
 *
 * TODO(#850): hledání číslem dokladu (dnes jménem zákazníka, od nejnovějšího, ne podle shody), filtr podle faktury.
 * TODO(#596): člen s právem na peníze.
 *
 * @implements RecordKind<Document>
 */
final readonly class CreditNotesRecordKind implements OwnerOnly, RecordKind
{
    public const string NAME = 'credit_notes';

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
            FilterSchema::PERSON => FilterSchema::reference('Zákazník zakázky, jejíž dobropisy chceš.'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, jejíž dobropisy chceš.'),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return Document::query()->where('state', Document::ISSUED)->where('doc_type', CreditNoteType::NAME);
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = JobFilter::apply(JobFilter::ofCustomerMatching($records, $text), $query)->orderByDesc('issued_at')->orderByDesc('id');

        return $query->top($found, fn (Document $document) => $this->row($document));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page(JobFilter::apply($records, $query), fn (Document $document) => $this->row($document), 'issued_at');
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $document = $records->find($address->id);
        if ($document === null) {
            return null;
        }
        $payment = IssuedPayment::of($document);
        // TODO(#1879): zákazník z dokladu (`DocumentCustomer`), aby ho měl i doklad bez zakázky.
        $customer = $document->job_id === null ? null : Job::query()->whereKey($document->job_id)->value('customer_person_id');

        return [
            'address' => $address->toString(),
            'number' => $payment->documentNumber,
            'buyer' => $this->buyer($document),
            'issue_date' => $document->issue_date,
            'taxable_date' => $document->taxable_date,
            'correction_reason' => $document->correction_reason,
            'payable_hellers' => $payment->payable,
            'currency' => $payment->currency,
            'totals' => $document->totals,
            'lines' => array_map(fn (object $line) => [
                'name' => $line->name,
                'quantity' => $line->quantity,
                'unit' => $line->unit,
                'unit_price_hellers' => $line->unit_price,
                'vat_code' => $line->vat_code,
                'vat_rate_bp' => $line->vat_rate_bp,
            ], DocumentLines::of($document)),
            'invoice' => $document->original_document_id === null ? null : (new RecordAddress(InvoicesRecordKind::NAME, $document->original_document_id))->toString(),
            'job' => $document->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $document->job_id))->toString(),
            'customer' => is_string($customer) ? (new RecordAddress(PeopleRecordKind::NAME, $customer))->toString() : null,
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

    /** Pojistka za {@see OwnerOnly}: kdo není vlastník, nedostane žádný doklad, ani kdyby registr odmítnutí minul. */
    public function excluded(Builder $query, Actor $actor): Builder
    {
        return CompanyRoles::ownerActs($actor) ? $query : $query->whereKey([]);
    }

    /** „Dobropis 2026000001“, pod ním odběratel a záporná částka („Jan Novák, -1 000 Kč“). */
    private function row(Document $document): RecordRow
    {
        $payment = IssuedPayment::of($document);

        return new RecordRow(
            new RecordAddress(self::NAME, $document->id),
            'Dobropis '.$payment->documentNumber,
            implode(', ', array_filter([$this->buyer($document), SpokenAmount::of($payment->payable, $payment->currency)])),
            $document->issued_at?->toImmutable()->setTimezone(Company::current()->timezone->name),
        );
    }

    private function buyer(Document $document): ?string
    {
        $buyer = $document->buyer_snapshot['name'] ?? null;

        return is_string($buyer) ? $buyer : null;
    }
}
