<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Šev 1 (#1570, díl „doklady“): redakce vstupů příkazů dokladů přes `ErasePerson`. Vystavený doklad se výmazem nemění,
 * nevystavený koncept zmizí (`ErasePersonDraftsTest`).
 *
 * | Vstup příkazu | Po výmazu zákazníka |
 * |---|---|
 * | položky konceptu (`ReviseInvoiceDraft`), i sloučeného, smazaného konceptu, konceptu bez zakázky a neprovedené | pole `null` |
 * | odběratel z karty (`IssueDocument`), i u neprovedeného vystavení | pole `null` |
 * | důvod neprovedeného vystavení (`IssueDocument`): u odhadnuté sazby DPH jmenuje položky | `null`, i u vystavení, které proběhne souběžně s výmazem; kód odmítnutí zůstane |
 * | totéž u konceptu psaného pro vymazaného, když se vystavit zkusil až po přechodu zakázky na jiného | `null` u smazaného i dřív zahozeného |
 * | odběratel z karty, podle které se koncept psaný pro vymazaného vystavil novému zákazníkovi | beze změny |
 * | vystavení, které k vymazanému přijde až po výmazu a neprojde | uloží se bez odběratele, opakování dopadne stejně |
 * | zpráva souhlasu, částka, otisk náhledu, opravy dobropisu, ID a verze | beze změny |
 * | zakázka přepsaná na jiného zákazníka: položky z doby vymazaného | pole `null` |
 * | tatáž zakázka před vymazaným a po něm, koncept na člověka přiřazený k zakázce, která pak přešla | beze změny |
 * | jiný zákazník, jiná firma | beze změny |
 * | vystavený doklad (snímek odběratele, položky, pečeť) | beze změny |
 */

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: mixed, reason: mixed}> */
function documentInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', [ReviseInvoiceDraft::class, IssueDocument::class, IssueCreditNote::class])->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
}

function documentOk(Company $company, Action $action): array
{
    $result = CompanyActions::run($company, $action, actor: Actor::tradesman($company->id, (string) Str::uuid7()));
    expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

    return $result->data;
}

/** Vystavení konceptu ze vstupu karty s odběratelem; `$payable` jiná než náhled = neprojde. */
function cardIssue(Company $company, string $document, ?int $payable = null, ?string $approved = null): IssueDocument
{
    $preview = Issuing::preview($company, $document);
    $draft = DocumentDrafts::load($company, $document);

    return IssueDocument::ofCard([
        'document_id' => $document, 'expected_version' => $draft->version, 'payable' => $payable ?? $preview->totals->payable, 'preview_digest' => $preview->digest(),
        'payment_method' => 'cash', 'due_days' => 14, 'bank_account_id' => null,
        'preview' => ['buyer' => CompanyContext::run($company->id, fn () => Parties::buyer($draft))],
    ], $approved);
}

/** Úprava konceptu s položkou, která jmenuje `$name`. */
function reviseNaming(Company $company, string $document, string $name): void
{
    documentOk($company, new ReviseInvoiceDraft($document, DocumentDrafts::load($company, $document)->version, [DraftRevisions::line(name: "Pokládka u {$name}")]));
}

/** Vystavená faktura, neprovedené vystavení i úprava, smazaný koncept a koncept bez zakázky; vrátí ID vystavené. */
function documentsNaming(Company $company, string $customer, string $name): string
{
    DocumentDrafts::withDocumentDetails($company);
    $job = Jobs::create($company, $customer);
    $create = fn (Action $action): string => (string) documentOk($company, $action)['document_id'];
    $issued = $create(new CreateDocumentDraft($job, InvoiceType::NAME));
    reviseNaming($company, $issued, $name);
    expect(Issuing::run($company, cardIssue($company, $issued, 1, "souhlas {$issued}"))->outcome)->toBe(Outcome::Rejected)
        ->and(Issuing::run($company, cardIssue($company, $issued, approved: "souhlas {$issued}"))->ok())->toBeTrue()
        ->and(DraftRevisions::revise($company, $issued, 3, [DraftRevisions::line(name: "Lišty pro {$name}")])->outcome)->toBe(Outcome::Rejected);
    $deleted = $create(new CreateDocumentDraft($job, InvoiceType::NAME));
    reviseNaming($company, $deleted, $name);
    documentOk($company, new DeleteDocumentDraft($deleted, 2));
    $direct = $create(CreateDocumentDraft::forPerson($customer, InvoiceType::NAME));
    reviseNaming($company, $direct, $name);
    $gone = $create(CreateDocumentDraft::forPerson($customer, InvoiceType::NAME));
    reviseNaming($company, $gone, $name);
    documentOk($company, new DeleteDocumentDraft($gone, 2));

    return $issued;
}

/** Názvy položek ze vstupů úprav konceptů, v pořadí vzniku; `null` = redigované. */
function revisedNames(Company $company): array
{
    return array_values(array_map(fn (array $row) => $row['input']['lines'][0]['name'] ?? null, array_filter(documentInvocations($company), fn (array $row) => $row['type'] === ReviseInvoiceDraft::class)));
}

function eraseForDocuments(Company $company, string $person): void
{
    documentOk($company, new ErasePerson($person));
}

it('položky konceptů a odběratel z karty zmizí ze vstupů u vymazaného i sloučeného, doklad a ostatní vstupy zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana Horáková', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $issued = documentsNaming($a, $from, 'Horákové');
    documentsNaming($a, $into, 'Horákové');
    $theirOwn = documentInvocations($a);
    documentsNaming($a, People::create($a, 'Petr Malý', '+420777000333'), 'Malého');
    documentsNaming($b, People::create($b, 'Jana Horáková', '+420777000111'), 'Horákové');
    People::merge($a, $from, $into);
    [$before, $foreign] = [documentInvocations($a), documentInvocations($b)];
    $document = fn (): array => [DocumentDrafts::load($a, $issued)->getAttributes(), DraftRevisions::stored($a, $issued)];
    $sealed = $document();
    expect($theirOwn)->toHaveCount(14)
        ->and(json_encode($sealed, JSON_UNESCAPED_UNICODE))->toContain('Pokládka u Horákové', 'Jana Horáková');

    eraseForDocuments($a, $into);

    $after = documentInvocations($a);
    expect(array_diff_key($after, $theirOwn))->toBe(array_diff_key($before, $theirOwn))
        ->and(documentInvocations($b))->toBe($foreign)
        ->and($document())->toBe($sealed);
    $fields = [ReviseInvoiceDraft::class => 'lines', IssueDocument::class => 'expectedBuyer'];
    foreach (array_intersect_key($after, $theirOwn) as $id => $row) {
        $field = $fields[$row['type']];
        expect($before[$id]['input'][$field])->not->toBeNull()
            // Zpráva souhlasu, částka, otisk, ID a výsledek zůstávají, u úpravy i důvod.
            ->and($row)->toEqual([...$before[$id], ...($row['type'] === IssueDocument::class ? ['reason' => null] : []), 'input' => [...$before[$id]['input'], $field => null]]);
    }
});

it('vystavení, které k vymazanému neprojde až po výmazu, se uloží bez odběratele a opakování dopadne stejně', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jana Horáková', '+420777000111');
    $issue = cardIssue($a, documentsNaming($a, $customer, 'Horákové') ?: '', 1);
    eraseForDocuments($a, $customer);

    foreach ([1, 2] as $attempt) {
        expect(Issuing::run($a, $issue, key: 'po-vymazu')->ok())->toBeFalse("pokus {$attempt}");
    }

    $late = array_slice(documentInvocations($a), -2);
    expect(array_column($late, 'type'))->toBe([IssueDocument::class, IssueDocument::class])
        ->and(array_column(array_column($late, 'input'), 'expectedBuyer'))->toBe([null, null]);
});

it('u zakázky přepsané na jiného zákazníka zmizí jen položky z doby, kdy byla vymazaného', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $first = People::create($a, 'Eva Tichá', '+420777000444');
    $last = People::create($a, 'Petr Malý', '+420777000333');
    $move = fn (string $job, string $customer) => documentOk($a, new ChangeJobCustomer($job, $customer, Jobs::load($a, $job)->version));
    $job = Jobs::create($a, $first);
    $draft = DocumentDrafts::create($a, job: $job);
    reviseNaming($a, $draft, 'Tiché');
    $move($job, $erased);
    reviseNaming($a, $draft, 'Horákové');
    // Koncept na člověka bez zakázky se k jeho zakázce přiřadí a přejde s ní.
    $direct = (string) documentOk($a, CreateDocumentDraft::forPerson($erased, InvoiceType::NAME))['document_id'];
    reviseNaming($a, $direct, 'Horákové přímo');
    documentOk($a, new AssignDocumentToJob($direct, $job));
    reviseNaming($a, $direct, 'Horákové na zakázce');
    $move($job, $last);
    reviseNaming($a, $draft, 'Malého');
    reviseNaming($a, $direct, 'Malého přímo');

    eraseForDocuments($a, $erased);

    expect(revisedNames($a))->toBe(['Pokládka u Tiché', null, null, null, 'Pokládka u Malého', 'Pokládka u Malého přímo']);
});

it('koncept na člověka upravený dřív, než k němu jeho zakázka přešla, se rediguje podle člověka', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $direct = (string) documentOk($a, CreateDocumentDraft::forPerson($erased, InvoiceType::NAME))['document_id'];
    reviseNaming($a, $direct, 'Horákové');
    $job = Jobs::create($a, $other);
    documentOk($a, new ChangeJobCustomer($job, $erased, 1));
    documentOk($a, new AssignDocumentToJob($direct, $job));
    documentOk($a, new ChangeJobCustomer($job, $other, 2));
    reviseNaming($a, $direct, 'Malého');

    eraseForDocuments($a, $erased);

    expect(revisedNames($a))->toBe([null, 'Pokládka u Malého']);
});

it('u dobropisu zmizí jen důvod opravy, opravené položky a částka zůstanou', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    expect(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();
    $input = fn (): array => array_values(documentInvocations($company))[0]['input'];
    $before = $input();

    eraseForDocuments($company, Jobs::load($company, (string) DocumentDrafts::load($company, $invoice)->job_id)->customer_person_id);

    expect($input())->toEqual([...$before, 'reason' => null])
        ->and($input()['corrections'])->toEqual([CreditNotes::quantity(2, '1')]);
});

it('důvod odmítnutého vystavení s názvem položky zmizí, i když vstup žádný osobní údaj nenese; cizí zůstane', function () {
    [$a] = Companies::two();
    DocumentDrafts::withDocumentDetails($a);
    DraftRevisions::payer($a);
    $people = [People::create($a, 'Jana Horáková', '+420777000111'), People::create($a, 'Petr Malý', '+420777000333')];
    foreach ($people as $person) {
        $draft = Issuing::draft($a, [DraftRevisions::line('standard', 'Koupelna u zákazníka', estimated: true)], DocumentDrafts::create($a, job: Jobs::create($a, $person)));
        // Přímé vystavení: odběratel ve vstupu není, redakce by záznam podle vstupu přeskočila.
        expect(Issuing::run($a, IssueDocument::direct($draft, DocumentDrafts::load($a, $draft)->version, 1, 'x', PaymentMethod::Cash))->rejectionCode(''))->toBe(DocumentContent::INCOMPLETE);
    }
    $attempts = fn (): array => array_values(array_filter(documentInvocations($a), fn (array $row): bool => $row['type'] === IssueDocument::class));
    [$before, $other] = $attempts();
    expect($before['reason'])->toContain('Koupelna u zákazníka');

    eraseForDocuments($a, $people[0]);

    expect($attempts())->toEqual([[...$before, 'reason' => null], $other])
        ->and($before['result'])->toContain(DocumentContent::INCOMPLETE);
});

it('důvod odmítnutého vystavení zmizí i z pokusu po přechodu zakázky na jiného, když koncept psaný pro vymazaného už není', function () {
    [$a] = Companies::two();
    DocumentDrafts::withDocumentDetails($a);
    DraftRevisions::payer($a);
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $next = People::create($a, 'Petr Malý', '+420777000333');
    $attempts = [];
    foreach (['mazaný výmazem', 'zahozený řemeslníkem'] as $fate) {
        $draft = Issuing::draft($a, [DraftRevisions::line('standard', 'Koupelna u Horákové', estimated: true)], DocumentDrafts::create($a, job: $job = Jobs::create($a, $erased)));
        documentOk($a, new ChangeJobCustomer($job, $next, 1));
        $version = DocumentDrafts::load($a, $draft)->version;
        $attempt = Issuing::run($a, IssueDocument::direct($draft, $version, 1, 'x', PaymentMethod::Cash));
        expect($attempt->rejectionCode(''))->toBe(DocumentContent::INCOMPLETE);
        $attempts[$fate] = $attempt->invocationId;
        if ($fate === 'zahozený řemeslníkem') {
            documentOk($a, new DeleteDocumentDraft($draft, $version));
        }
    }
    $reasons = fn (): array => array_map(fn (?string $id) => documentInvocations($a)[$id]['reason'], $attempts);
    expect(implode($reasons()))->toContain('Koupelna u Horákové');

    eraseForDocuments($a, $erased);

    expect($reasons())->toBe(['mazaný výmazem' => null, 'zahozený řemeslníkem' => null]);
});

it('koncept psaný pro vymazaného a vystavený novému zákazníkovi drží ve vstupu odběratele z karty', function () {
    [$a] = Companies::two();
    DocumentDrafts::withDocumentDetails($a);
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $draft = DocumentDrafts::create($a, job: $job = Jobs::create($a, $erased));
    reviseNaming($a, $draft, 'Horákové');
    documentOk($a, new ChangeJobCustomer($job, People::create($a, 'Petr Malý', '+420777000333'), 1));
    $issued = Issuing::run($a, cardIssue($a, $draft));
    expect($issued->ok())->toBeTrue($issued->reason ?? '');
    $before = documentInvocations($a)[$issued->invocationId];
    expect($before['input']['expectedBuyer']['name'])->toBe('Petr Malý');

    eraseForDocuments($a, $erased);

    expect(documentInvocations($a)[$issued->invocationId])->toBe($before);
});
