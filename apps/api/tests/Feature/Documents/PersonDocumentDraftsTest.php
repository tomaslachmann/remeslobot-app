<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\People;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Koncept faktury na člověka bez zakázky (#1885, story #1659, ADR 0002): typ dokladu říká, jestli smí být bez zakázky,
 * dobropis dědí zařazení své faktury a sloučení lidí převede koncepty.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | koncept faktury na člověka bez zakázky | vznikne |
 * | dobropis k faktuře bez zakázky | patří témuž člověku |
 * | dobropis „na člověka“ k faktuře se zakázkou | odmítnuto |
 * | vystavení faktury bez zakázky | číslo z téže řady, pečeť, odběratel z údajů člověka; kontrola náhledu platí |
 * | ruční platba a storno na fakturu bez zakázky | projde; strop dohod na člověka |
 * | sloučení lidí | koncept přejde na sloučený záznam |
 * | cizí firma | 404 |
 */

function personDraft(Company $company, string $person, string $type = InvoiceType::NAME, ?string $original = null): Result
{
    DocumentDrafts::withDocumentDetails($company);

    return CompanyActions::run($company, CreateDocumentDraft::forPerson($person, $type, $original));
}

function personDraftId(Company $company, string $person): string
{
    $result = personDraft($company, $person);

    return CompanyActions::string($result->data['document_id'] ?? null, 'Koncept na člověka nevznikl: '.$result->reason);
}

/** Vystavená faktura na člověka `$person` s pevným obsahem na `$payable` haléřů. */
function personInvoice(Company $company, string $person, int $payable = 237500): string
{
    $id = personDraftId($company, $person);
    CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: $payable));

    return $id;
}

it('koncept faktury na člověka bez zakázky vznikne a událost nese člověka', function () {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');

    $id = personDraftId($company, $person);

    expect(DocumentDrafts::load($company, $id)->only(['job_id', 'person_id', 'doc_type', 'state', 'version']))
        ->toBe(['job_id' => null, 'person_id' => $person, 'doc_type' => InvoiceType::NAME, 'state' => Document::DRAFT, 'version' => 1])
        ->and(CompanyActions::events($company, 'document.'))->toEqual([
            ['type' => 'document.draft_created', 'aggregate_id' => $id, 'payload' => ['job_id' => null, 'person_id' => $person, 'doc_type' => InvoiceType::NAME]],
        ]);
});

it('dobropis k faktuře bez zakázky patří témuž člověku', function () {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $invoice = personInvoice($company, $person);

    $result = personDraft($company, $person, CreditNoteType::NAME, $invoice);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($company, (string) $result->data['document_id'])->only(['job_id', 'person_id', 'original_document_id']))
        ->toBe(['job_id' => null, 'person_id' => $person, 'original_document_id' => $invoice]);
});

it('dobropis s jiným zařazením, než má faktura, se odmítne a nic nevznikne', function (Closure $action) {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $other = People::create($company, 'Jana Horáková', '+420777100301');
    $jobInvoice = DocumentDrafts::create($company);
    DocumentDrafts::issue($company, $jobInvoice);
    $personInvoice = personInvoice($company, $person);
    $count = DocumentDrafts::count($company);

    $result = CompanyActions::run($company, $action(compact('company', 'person', 'other', 'jobInvoice', 'personInvoice')));

    expect($result->rejectionCode('ok'))->toBe('invalid_original')
        ->and(DocumentDrafts::count($company))->toBe($count);
})->with([
    'na člověka k faktuře se zakázkou' => [fn (array $s) => CreateDocumentDraft::forPerson($s['person'], CreditNoteType::NAME, $s['jobInvoice'])],
    'na jiného člověka' => [fn (array $s) => CreateDocumentDraft::forPerson($s['other'], CreditNoteType::NAME, $s['personInvoice'])],
    'k zakázce u faktury bez zakázky' => [fn (array $s) => new CreateDocumentDraft(DocumentDrafts::job($s['company']), CreditNoteType::NAME, $s['personInvoice'])],
]);

it('doklad patří právě jednomu, typ bez zakázky nedovolený se odmítne a sloučený člověk taky', function (Closure $action, string $code) {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    // Typ, který něco neopravuje a bez zakázky být nesmí (dnes takový registr nemá).
    $jobOnly = Mockery::mock(DocumentType::class);
    $jobOnly->allows(['name' => 'job_only', 'corrects' => null, 'allowsWithoutJob' => false]);
    app()->instance(DocumentTypes::class, new DocumentTypes([new InvoiceType, new CreditNoteType, $jobOnly]));
    $into = People::create($company, 'Petr Svoboda', '+420777100301');

    $result = CompanyActions::run($company, $action($company, $person, $into));

    expect($result->rejectionCode('ok'))->toBe($code)->and(DocumentDrafts::count($company))->toBe(0);
})->with([
    'ani zakázka, ani člověk' => [fn () => new CreateDocumentDraft(null, InvoiceType::NAME), 'owner_required'],
    'zakázka i člověk' => [fn (Company $company, string $person) => new CreateDocumentDraft(DocumentDrafts::job($company), InvoiceType::NAME, null, $person), 'owner_required'],
    'typ jen u zakázky' => [fn (Company $company, string $person) => CreateDocumentDraft::forPerson($person, 'job_only'), 'job_required'],
    'dobropis na člověka bez faktury' => [fn (Company $company, string $person) => CreateDocumentDraft::forPerson($person, CreditNoteType::NAME), 'original_required'],
    'sloučený člověk' => [function (Company $company, string $person, string $into) {
        People::merge($company, $person, $into);

        return CreateDocumentDraft::forPerson($person, InvoiceType::NAME);
    }, UnmergedPerson::MERGED],
]);

it('vystavení faktury bez zakázky: číslo z téže řady, pečeť, odběratel z údajů člověka a kontrola náhledu platí', function () {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $first = DocumentDrafts::take($company);
    $id = Issuing::draft($company, [Issuing::freeRow()], personDraftId($company, $person));
    $seen = Issuing::preview($company, $id);

    $stale = Issuing::run($company, Issuing::input($company, $id, $seen->totals->payable + 100, $seen->digest()));
    $issued = Issuing::run($company, Issuing::action($company, $id));

    $document = DocumentDrafts::load($company, $id);
    expect($stale->rejectionCode('ok'))->toBe('total_changed')
        ->and($issued->ok())->toBeTrue($issued->reason ?? '')
        ->and($issued->data['number'] ?? null)->toBe($first + 1)
        ->and([$document->state, $document->doc_type, $document->job_id, $document->seal_no !== null])->toBe([Document::ISSUED, InvoiceType::NAME, null, true])
        ->and(array_intersect_key($document->buyer_snapshot ?? [], ['person_id' => 1, 'name' => 1]))->toEqual(['person_id' => $person, 'name' => 'Petr Svoboda']);
});

it('ruční platba a storno na fakturu bez zakázky projdou a strop dohod je na člověka', function () {
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $invoice = personInvoice($company, $person);
    $tradesman = Actor::tradesman($company->id, $owner->id);

    $paid = CompanyActions::run($company, new RecordManualPayment($invoice, 100000), actor: $tradesman);
    $payment = CompanyActions::string($paid->data['payment_id'] ?? null, 'Platba nevznikla: '.$paid->reason);
    $reversed = CompanyActions::run($company, new ReversePayment($payment), actor: $tradesman);

    expect([$paid->ok(), $reversed->ok()])->toBe([true, true])
        ->and(CompanyContext::run($company->id, fn () => [(new RecordManualPayment($invoice, 100000))->customerId(), (new ReversePayment($payment))->customerId()]))
        ->toBe([$person, $person]);
});

it('sloučení lidí převede koncept na výsledného a posune verzi; vystavený doklad a doklad u zakázky zůstanou', function () {
    $company = Companies::create('Hájek');
    $from = People::create($company, 'Petr Svoboda', '+420777100300');
    $into = People::create($company, 'Petr Svoboda', '+420777100301');
    $draft = personDraftId($company, $from);
    $issued = personInvoice($company, $from);
    $jobDraft = DocumentDrafts::create($company);

    People::merge($company, $from, $into);

    expect(DocumentDrafts::load($company, $draft)->only(['person_id', 'version']))->toBe(['person_id' => $into, 'version' => 2])
        // TODO(#1882): vystavený doklad bez zakázky převede sloučení až výjimka v ochraně neměnnosti.
        ->and(DocumentDrafts::load($company, $issued)->person_id)->toBe($from)
        ->and(DocumentDrafts::load($company, $jobDraft)->only(['person_id', 'version']))->toBe(['person_id' => null, 'version' => 1]);
});

it('sloučení lidí s rozepsaným dobropisem: koncept přejde na výsledného, faktura zůstane a dobropis se nevystaví', function () {
    // Dnešní chování zdokumentované; TODO(#1882): faktura sloučeného člověka se převede a dobropis pak půjde vystavit.
    $company = Companies::create('Hájek');
    $from = People::create($company, 'Petr Svoboda', '+420777100300');
    $into = People::create($company, 'Petr Svoboda', '+420777100301');
    $invoice = personInvoice($company, $from);
    $creditNote = CompanyActions::string(personDraft($company, $from, CreditNoteType::NAME, $invoice)->data['document_id'] ?? null, 'Dobropis nevznikl.');

    People::merge($company, $from, $into);

    expect(DocumentDrafts::load($company, $creditNote)->only(['person_id', 'version', 'original_document_id']))->toBe(['person_id' => $into, 'version' => 2, 'original_document_id' => $invoice])
        ->and(DocumentDrafts::load($company, $invoice)->person_id)->toBe($from)
        ->and(personDraft($company, $into, CreditNoteType::NAME, $invoice)->rejectionCode('ok'))->toBe('invalid_original');
});

it('strop dohod: platba na fakturu člověka A se pod stropem člověka B odmítne a nic nezapíše', function () {
    $company = Companies::create('Hájek');
    $a = People::create($company, 'Petr Svoboda', '+420777100300');
    $b = People::create($company, 'Jana Horáková', '+420777100301');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $invoice = personInvoice($company, $a);
    GrantedAreas::install(true);
    $payment = new RecordManualPayment($invoice, 100000);

    $result = app(Actions::class)->run(GateCeiling::under(Actor::assistantFor($company->id, $owner->id), $payment::class, $b), $payment);

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::OUTSIDE_SCOPE])
        ->and(CompanyActions::count($company, 'payments'))->toBe(0);
});

it('cizí člověk ani cizí faktura bez zakázky koncept nezaloží: 404', function () {
    [$a, $b] = Companies::two();
    $person = People::create($a, 'Petr Svoboda', '+420777100300');
    $invoice = personInvoice($a, $person);

    expect(fn () => personDraft($b, $person))->toThrow(ModelNotFoundException::class)
        ->and(fn () => personDraft($b, People::create($b, 'Jana Horáková', '+420777100301'), CreditNoteType::NAME, $invoice))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::count($b))->toBe(0);
});
