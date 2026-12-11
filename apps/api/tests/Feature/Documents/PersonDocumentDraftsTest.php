<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\AssignDocumentToJob;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Koncept faktury na člověka bez zakázky (#1885, story #1659, ADR 0002): typ dokladu říká, jestli smí být bez zakázky,
 * dobropis dědí zařazení své faktury a sloučení lidí převede koncepty i vystavené doklady (#1882). Doklad bez zakázky jde
 * jednou přiřadit k zakázce téhož zákazníka (#1882); nic jiného se na vystaveném dokladu nezmění.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | koncept faktury na člověka bez zakázky | vznikne |
 * | dobropis k faktuře bez zakázky | patří témuž člověku |
 * | dobropis „na člověka“ k faktuře se zakázkou | odmítnuto |
 * | vystavení faktury bez zakázky | číslo z téže řady, pečeť, odběratel z údajů člověka; kontrola náhledu platí |
 * | ruční platba a storno na fakturu bez zakázky | projde; strop dohod na člověka |
 * | sloučení lidí | koncept i vystavený doklad přejdou na sloučený záznam; číslo a pečeť beze změny |
 * | sloučení s rozepsaným dobropisem | faktura i dobropis přejdou, dobropis jde vystavit |
 * | „přiřaď ji ke koupelně“ | doklad je u zakázky; číslo, pečeť, snímek i verze beze změny; dobropis jde s ní |
 * | zakázka jiného zákazníka | odmítnuto |
 * | doklad už zakázku má | odmítnuto |
 * | dobropis sám | odmítnuto, jde jen s fakturou |
 * | přímý zápis do vystaveného dokladu mimo zařazení nebo převod na člověka mimo sloučení | databáze odmítne |
 * | cizí firma (i cizí doklad nebo zakázka při přiřazení) | 404 |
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

it('sloučení lidí převede koncept (s novou verzí) i vystavený doklad (beze změny obsahu); doklad u zakázky zůstane', function () {
    $company = Companies::create('Hájek');
    $from = People::create($company, 'Petr Svoboda', '+420777100300');
    $into = People::create($company, 'Petr Svoboda', '+420777100301');
    $draft = personDraftId($company, $from);
    $issued = personInvoice($company, $from);
    $sealed = DocumentDrafts::load($company, $issued)->only(['number', 'seal_hash', 'buyer_snapshot', 'totals', 'version']);
    $jobDraft = DocumentDrafts::create($company);

    People::merge($company, $from, $into);

    expect(DocumentDrafts::load($company, $draft)->only(['person_id', 'version']))->toBe(['person_id' => $into, 'version' => 2])
        ->and(DocumentDrafts::load($company, $issued)->person_id)->toBe($into)
        ->and(DocumentDrafts::load($company, $issued)->only(['number', 'seal_hash', 'buyer_snapshot', 'totals', 'version']))->toBe($sealed)
        ->and(DocumentDrafts::load($company, $jobDraft)->only(['person_id', 'version']))->toBe(['person_id' => null, 'version' => 1]);
});

it('sloučení lidí s rozepsaným dobropisem: faktura i dobropis přejdou na výsledného a dobropis jde vystavit', function () {
    $company = Companies::create('Hájek');
    $from = People::create($company, 'Petr Svoboda', '+420777100300');
    $into = People::create($company, 'Petr Svoboda', '+420777100301');
    $invoice = personInvoice($company, $from);
    $creditNote = CompanyActions::string(personDraft($company, $from, CreditNoteType::NAME, $invoice)->data['document_id'] ?? null, 'Dobropis nevznikl.');

    People::merge($company, $from, $into);

    expect(DocumentDrafts::load($company, $creditNote)->only(['person_id', 'version', 'original_document_id']))->toBe(['person_id' => $into, 'version' => 2, 'original_document_id' => $invoice])
        ->and(DocumentDrafts::load($company, $invoice)->person_id)->toBe($into)
        ->and(personDraft($company, $into, CreditNoteType::NAME, $invoice)->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new IssueDocumentContent($creditNote, lumpSum: 100000))->ok())->toBeTrue();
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

it('cizí doklad ani cizí zakázka se k zakázce nepřiřadí: 404 a doklad zůstane bez zakázky', function () {
    [$a, $b] = Companies::two();
    $person = People::create($a, 'Petr Svoboda', '+420777100300');
    $invoice = personInvoice($a, $person);
    $foreignJob = Jobs::create($b, People::create($b, 'Jana Horáková', '+420777100301'));

    expect(fn () => CompanyActions::run($b, new AssignDocumentToJob($invoice, $foreignJob)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => CompanyActions::run($a, new AssignDocumentToJob($invoice, $foreignJob)))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::load($a, $invoice)->only(['job_id', 'person_id']))->toBe(['job_id' => null, 'person_id' => $person])
        ->and(CompanyActions::events($a, 'document.assigned_to_job'))->toBe([]);
});

it('„přiřaď ji ke koupelně“: faktura i její dobropis jsou u zakázky, číslo, pečeť, snímek i verze faktury beze změny', function () {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $job = Jobs::create($company, $person);
    $invoice = personInvoice($company, $person);
    $creditNote = CompanyActions::string(personDraft($company, $person, CreditNoteType::NAME, $invoice)->data['document_id'] ?? null, 'Dobropis nevznikl.');
    $sealed = DocumentDrafts::load($company, $invoice)->only(['number', 'seal_hash', 'buyer_snapshot', 'totals', 'version', 'issued_at']);

    $result = CompanyActions::run($company, new AssignDocumentToJob($invoice, $job));

    expect($result->data)->toEqual(['document_id' => $invoice, 'job_id' => $job, 'corrections' => 1])
        ->and(DocumentDrafts::load($company, $invoice)->only(['job_id', 'person_id']))->toBe(['job_id' => $job, 'person_id' => null])
        ->and(DocumentDrafts::load($company, $invoice)->only(['number', 'seal_hash', 'buyer_snapshot', 'totals', 'version', 'issued_at']))->toEqual($sealed)
        ->and(DocumentDrafts::load($company, $creditNote)->only(['job_id', 'person_id', 'version']))->toBe(['job_id' => $job, 'person_id' => null, 'version' => 2])
        ->and(array_column(CompanyActions::events($company, 'document.assigned_to_job'), 'payload'))
        ->toEqual([['job_id' => $job, 'person_id' => $person, 'doc_type' => InvoiceType::NAME, 'corrections' => 1]])
        ->and(CompanyActions::run($company, new IssueDocumentContent($creditNote, lumpSum: 100000))->ok())->toBeTrue();
});

it('přiřazení se odmítne a nic nezmění: zakázka jiného zákazníka, doklad už u zakázky, dobropis sám', function () {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $job = Jobs::create($company, $person);
    $otherJob = DocumentDrafts::job($company);
    $invoice = personInvoice($company, $person);
    $creditNote = CompanyActions::string(personDraft($company, $person, CreditNoteType::NAME, $invoice)->data['document_id'] ?? null, 'Dobropis nevznikl.');

    $codes = fn (): array => [
        CompanyActions::run($company, new AssignDocumentToJob($invoice, $otherJob))->rejectionCode('ok'),
        CompanyActions::run($company, new AssignDocumentToJob($creditNote, $job))->rejectionCode('ok'),
    ];

    expect($codes())->toBe(['job_of_other_customer', 'correction_follows_original'])
        ->and(DocumentDrafts::load($company, $invoice)->only(['job_id', 'person_id']))->toBe(['job_id' => null, 'person_id' => $person])
        ->and(CompanyActions::run($company, new AssignDocumentToJob($invoice, $job))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new AssignDocumentToJob($invoice, $job))->rejectionCode('ok'))->toBe('document_has_job')
        ->and(CompanyActions::events($company, 'document.assigned_to_job'))->toHaveCount(1);
});

it('databáze u vystaveného dokladu dovolí jen zařazení: jiný sloupec, cizí zákazník ani přeřazení ze zakázky neprojdou', function (Closure $change) {
    $company = Companies::create('Hájek');
    $person = People::create($company, 'Petr Svoboda', '+420777100300');
    $invoice = personInvoice($company, $person);
    $jobs = ['own' => Jobs::create($company, $person), 'other' => DocumentDrafts::job($company)];
    CompanyActions::run($company, new AssignDocumentToJob(personInvoice($company, $person), $jobs['own']));
    $atJob = CompanyContext::run($company->id, fn () => (string) Document::query()->whereNotNull('job_id')->value('id'));

    expect(fn () => CompanyContext::run($company->id, fn () => DB::transaction(fn () => $change($invoice, $atJob, $jobs, $person))))
        ->toThrow(QueryException::class, 'issued_document_is_immutable');
})->with([
    'zařazení a k tomu jiný sloupec' => [fn (string $invoice, string $atJob, array $jobs) => DB::table('documents')->where('id', $invoice)->update(['job_id' => $jobs['own'], 'person_id' => null, 'due_date' => '2099-01-01'])],
    'zakázka jiného zákazníka' => [fn (string $invoice, string $atJob, array $jobs) => DB::table('documents')->where('id', $invoice)->update(['job_id' => $jobs['other'], 'person_id' => null])],
    'přeřazení dokladu, který zakázku má' => [fn (string $invoice, string $atJob, array $jobs, string $person) => DB::table('documents')->where('id', $atJob)->update(['job_id' => null, 'person_id' => $person])],
    'převod na člověka, který není výsledkem sloučení' => [fn (string $invoice, string $atJob, array $jobs) => DB::table('documents')->where('id', $invoice)->update(['person_id' => DB::table('jobs')->where('id', $jobs['other'])->value('customer_person_id')])],
]);
