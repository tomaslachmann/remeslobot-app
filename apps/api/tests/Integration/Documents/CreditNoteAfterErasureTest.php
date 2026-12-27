<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Snapshot\RequiredDetails;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Jobs;
use Tests\Support\Pdf\Poppler;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Dobropis k faktuře vymazaného zákazníka (#297, zásady výmazu 24. 12. 2026): doklad zůstává a musí jít opravit. Odběratel
 * dobropisu je ze zapečetěného snímku faktury, vymazanému se nic nevrací.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | faktura u zakázky i přímo na člověka, zákazník vymazaný | dobropis vystavený, odběratel přesně jako na faktuře; faktura beze změny, řetěz pečetí celý |
 * | vymazaný po vystavení dobropisu | pořád bez jména, fakturačních údajů a kontaktů |
 * | nová faktura vymazanému nebo k jeho zakázce | nevznikne ani koncept |
 * | koncept psaný pro předchozího zákazníka, který u zakázky vymazaného zůstal (#1570) | vystavit nejde, chybí odběratel |
 * | dobropis pod sloučeným člověkem | `person_merged` jako dřív |
 * | zákazník, který vymazaný není, se mezitím přejmenoval | odběratel dobropisu je dnešní jméno jako dřív |
 * | jiná firma | 404, nic nevznikne |
 * | PDF dobropisu vystaveného po výmazu | vznikne, odběratel jako na faktuře |
 * | faktura v přenesení daňové povinnosti (§ 92e), zákazník vymazaný | dobropis projde s DIČ odběratele ze snímku faktury |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek');
    $this->customerOf = fn (string $invoice): string => (string) CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $invoice)->job_id)->value('customer_person_id'));
    $this->erase = function (string $person, ?Company $company = null): void {
        $company ??= $this->company;
        $result = CompanyActions::run($company, new ErasePerson($person), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
    // Faktura u zakázky firmy s fakturačními údaji; vrátí fakturu a zákazníka.
    $this->jobInvoice = function (): array {
        $id = DocumentDrafts::create($this->company);
        GoldenDocuments::billedBuyer($this->company, $id);
        GoldenDocuments::issue($this->company, $id, CreditNotes::INVOICE);

        return [$id, ($this->customerOf)($id)];
    };
    // Faktura přímo na člověka bez zakázky.
    $this->personInvoice = function (): array {
        DocumentDrafts::withDocumentDetails($this->company);
        $person = People::create($this->company, 'Petr Svoboda', '+420777100300');
        $id = (string) CompanyActions::run($this->company, CreateDocumentDraft::forPerson($person, InvoiceType::NAME))->data['document_id'];
        GoldenDocuments::issue($this->company, $id, CreditNotes::INVOICE);

        return [$id, $person];
    };
    // Koncept dobropisu se stejným zařazením jako faktura, jak ho zakládá nástroj Báry.
    $this->draft = function (string $invoice): string {
        $document = DocumentDrafts::load($this->company, $invoice);
        $result = CompanyActions::run($this->company, new CreateDocumentDraft($document->job_id, CreditNoteType::NAME, $invoice, $document->person_id));

        return CompanyActions::string($result->data['document_id'] ?? null, 'Koncept dobropisu nevznikl: '.$result->reason);
    };
    $this->issue = fn (string $draft) => CreditNotes::run($this->company, IssueCreditNote::direct($draft, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON));
});

it('dobropis k faktuře vymazaného se vystaví s odběratelem z faktury a vymazanému se nic nevrátí', function (string $kind, string $name) {
    [$invoice, $person] = ($this->{$kind})();
    $before = DocumentDrafts::load($this->company, $invoice)->getAttributes();
    ($this->erase)($person);
    $skeleton = People::load($this->company, $person);

    $result = ($this->issue)(($this->draft)($invoice));
    $credit = DocumentDrafts::load($this->company, (string) ($result->data['document_id'] ?? ''));
    $after = People::load($this->company, $person);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($credit->state)->toBe(Document::ISSUED)
        ->and($credit->buyer_snapshot['name'] ?? null)->toBe($name)
        ->and($credit->buyer_snapshot)->toEqual(DocumentDrafts::load($this->company, $invoice)->buyer_snapshot)
        ->and(DocumentDrafts::load($this->company, $invoice)->getAttributes())->toBe($before)
        ->and(CompanyContext::run($this->company->id, fn () => SealChain::firstBreak()))->toBeNull()
        ->and($after['person']->getAttributes())->toBe($skeleton['person']->getAttributes())
        ->and([$after['person']->display_name, $after['identifiers']])->toBe([null, []]);
})->with([
    'u zakázky, firma s IČO a DIČ' => ['jobInvoice', 'Stavby Lipová s.r.o.'],
    'přímo na člověka' => ['personInvoice', 'Petr Svoboda'],
]);

it('nová faktura vymazanému nevznikne ani nejde vystavit', function () {
    [$jobInvoice, $customer] = ($this->jobInvoice)();
    [, $person] = ($this->personInvoice)();
    ($this->erase)($customer);
    ($this->erase)($person);
    // Koncept předchozího zákazníka u zakázky, která k vymazanému přešla, výmaz nechá.
    $draft = DocumentDrafts::create($this->company);
    $next = People::create($this->company, 'Jana Horáková', '+420777100302');
    expect(CompanyActions::run($this->company, new ChangeJobCustomer((string) DocumentDrafts::load($this->company, $draft)->job_id, $next, 1))->ok())->toBeTrue();
    ($this->erase)($next);

    expect(CompanyActions::run($this->company, CreateDocumentDraft::forPerson($person, InvoiceType::NAME))->rejectionCode('ok'))->toBe(UnmergedPerson::ERASED)
        ->and(CompanyActions::run($this->company, new CreateDocumentDraft(DocumentDrafts::load($this->company, $jobInvoice)->job_id, InvoiceType::NAME))->rejectionCode('ok'))->toBe(UnmergedPerson::ERASED)
        ->and(CompanyActions::run($this->company, new IssueDocumentContent($draft))->rejectionCode('ok'))->toBe(RequiredDetails::BUYER_NAME_MISSING);
});

it('dobropis pod starým ID sloučeného člověka se dál odmítne', function () {
    [$invoice, $person] = ($this->personInvoice)();
    People::merge($this->company, $person, People::create($this->company, 'Petr Svoboda ml.', '+420777100301'));

    expect(CompanyActions::run($this->company, CreateDocumentDraft::forPerson($person, CreditNoteType::NAME, $invoice))->rejectionCode('ok'))->toBe(UnmergedPerson::MERGED);
});

it('zákazník, který vymazaný není, má na dobropisu dnešní jméno', function () {
    [$invoice, $person] = ($this->personInvoice)();
    CompanyActions::run($this->company, new RunStatement('update persons set display_name = ? where id = ?', ['Petr Nový', $person]));

    $result = ($this->issue)(($this->draft)($invoice));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($this->company, (string) $result->data['document_id'])->buyer_snapshot['name'] ?? null)->toBe('Petr Nový');
});

it('jiná firma dobropis k faktuře vymazaného nezaloží a její doklady vymazané nejsou', function () {
    [$invoice, $person] = ($this->personInvoice)();
    ($this->erase)($person);
    $other = Companies::create('Malíři');
    $foreign = CreditNotes::invoice($other);

    expect(fn () => CompanyActions::run($other, CreateDocumentDraft::forPerson($person, CreditNoteType::NAME, $invoice)))->toThrow(ModelNotFoundException::class)
        ->and(CompanyContext::run($other->id, fn () => ErasedCustomerDocuments::includes(DocumentDrafts::load($other, $foreign))))->toBeFalse()
        ->and(CompanyContext::run($this->company->id, fn () => ErasedCustomerDocuments::includes(DocumentDrafts::load($this->company, $invoice))))->toBeTrue();
});

it('PDF dobropisu vystaveného po výmazu vznikne a nese odběratele z faktury', function () {
    [$company, $invoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2));
    ($this->erase)(Jobs::load($company, (string) $invoice->job_id)->customer_person_id, $company);

    $text = Poppler::flat(Poppler::text(PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice))));

    expect($text)->toContain('D2026000001', 'Opravuje fakturu č. 2026000001', 'Stavby Lipová s.r.o.');
});

it('dobropis v přenesení daňové povinnosti po výmazu projde s DIČ odběratele ze snímku faktury', function () {
    [$company, $invoice] = PdfDocuments::issue(true, GoldenTotals::all()['reverse-charge-92e']['input']);
    $customer = Jobs::load($company, (string) $invoice->job_id)->customer_person_id;
    ($this->erase)($customer, $company);

    $credit = PdfDocuments::creditNote($company, $invoice);

    expect($credit->state)->toBe(Document::ISSUED)
        ->and($credit->buyer_snapshot)->toEqual(DocumentDrafts::load($company, $invoice->id)->buyer_snapshot)
        ->and($credit->buyer_snapshot['dic'] ?? null)->toBe('CZ08812349')
        ->and(People::load($company, $customer)['person']->display_name)->toBeNull();
});
