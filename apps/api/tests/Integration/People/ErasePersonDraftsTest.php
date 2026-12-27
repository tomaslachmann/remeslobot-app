<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Nevystavené koncepty dokladů po výmazu zákazníka (#1570) přes `ErasePerson` (šev 1). Zakladatel 27. 12. 2026 na otázku,
 * zda má výmaz smazat i nevystavený koncept faktury jako nepřijatou nabídku: „Ano, smazat (Recommended)“. Souběh má
 * `ErasePersonConcurrencyTest`, vstupy příkazů `ErasePersonDocumentInputsTest`.
 *
 * | Koncept | Po výmazu |
 * |---|---|
 * | faktury u jeho zakázky, přímo na něj i člověka, který se do něj sloučil | zmizí i s položkami |
 * | faktury s kartou „Vystavit?“ | zmizí, karta se stáhne a vyprázdní, vystavit podle ní nejde |
 * | faktury z přijaté nabídky | zmizí, přijatá nabídka zůstane |
 * | dobropisu k vystavené faktuře, i s kartou | zmizí i s textem karty, faktura beze změny |
 * | vystavený doklad, jiný zákazník, jiná firma | beze změny; další faktura má další číslo v řadě |
 * | u zakázky, kde je vymazaný jen kontaktní osobou | beze změny |
 * | psaný pro vymazaného u zakázky, která přešla na jiného zákazníka | zmizí i s kartami z doby nového zákazníka |
 * | tentýž koncept, který řemeslník po přepsání upravil | zůstane i se svou pozdější kartou, karta z doby vymazaného se vyprázdní |
 * | psaný pro předchozího zákazníka u zakázky, která přešla k vymazanému, i přímo na něj a k ní přiřazený | zmizí i s kartou z doby předchozího: je o něm, nebo k ničemu |
 * | psaný přímo na vymazaného, přiřazený k zakázce, která pak přešla na jiného | zmizí |
 * | psaný pro vymazaného, po přechodu vystavený novému zákazníkovi | doklad i karta z doby nového zákazníka zůstanou |
 * | nový koncept po výmazu | `person_erased`; koncept dobropisu založit jde |
 * | opakovaný výmaz | nic nezmění |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([RenderQuotePdf::class]);
    Proposals::registerTestModules();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    $this->company = Companies::create('Hájek podlahy');
    DocumentDrafts::withDocumentDetails($this->company);
    Issuing::bankAccount($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
    $this->ok = function (Action $action): array {
        $result = Quotes::run($this->company, $action);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->write = fn (string $draft, string $line) => ($this->ok)(new ReviseInvoiceDraft($draft, DocumentDrafts::load($this->company, $draft)->version, [DraftRevisions::line(name: $line)]));
    $this->draft = function (string $job, string $line): string {
        $draft = DocumentDrafts::create($this->company, job: $job);
        ($this->write)($draft, $line);

        return $draft;
    };
    $this->direct = function (string $person, string $line): string {
        $draft = (string) ($this->ok)(CreateDocumentDraft::forPerson($person, InvoiceType::NAME))['document_id'];
        ($this->write)($draft, $line);

        return $draft;
    };
    $this->move = fn (string $job, string $customer) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version));
    $this->raise = fn (string $command, array $input): string => Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => $command, 'input' => $input]], $this->tradesman, subjectType: 'conversation'));
    $this->issueCard = fn (string $draft): string => ($this->raise)(IssueInvoiceCommand::NAME, CompanyContext::run($this->company->id, fn () => InvoiceCardInput::of(InvoiceCardInput::draft($draft), PaymentMethod::Cash, 14)));
    $this->card = fn (string $id): array => [Proposals::load($this->company, $id)->status, Proposals::load($this->company, $id)->payload['text']];
    $this->jana = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->petr = People::create($this->company, 'Petr Malý', '+420777000333');
});

/** @return list<string> názvy položek všech dokladů firmy */
function documentLineNames(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('document_lines')->orderBy('id')->pluck('name')->all());
}

it('koncepty faktur a dobropisů zmizí, vystavené, cizí a jiné firmy zůstanou a řada nemá díru', function () {
    $merged = People::create($this->company, 'Jana H.', '+420777000222');
    $job = Jobs::create($this->company, $this->jana);
    $issued = ($this->draft)($job, 'Vystavená Horákové');
    $first = Issuing::run($this->company, Issuing::action($this->company, $issued))->data['number'];
    DocumentDrafts::create($this->company, CreditNoteType::NAME, $job, $issued);
    ($this->draft)($job, 'Koncept Horákové');
    ($this->direct)($this->jana, 'Koncept bez zakázky');
    ($this->draft)(Jobs::create($this->company, $merged), 'Koncept sloučené');
    ($this->direct)($merged, 'Koncept sloučené bez zakázky');
    $neighbour = ($this->draft)(Jobs::create($this->company, $this->petr), 'Koncept Malého');
    $foreign = Companies::create('Novák instalace');
    $theirs = Issuing::draft($foreign, [DraftRevisions::line(name: 'Koncept jiné firmy')], DocumentDrafts::create($foreign, job: DocumentDrafts::job($foreign, '+420777000111')));
    People::merge($this->company, $merged, $this->jana);
    $sealed = fn (): array => [DocumentDrafts::load($this->company, $issued)->getAttributes(), DraftRevisions::stored($this->company, $issued)];
    $before = $sealed();

    ($this->ok)(new ErasePerson($this->jana));

    expect(documentLineNames($this))->toBe(['Vystavená Horákové', 'Koncept Malého'])
        ->and(CompanyActions::count($this->company, 'documents'))->toBe(2)
        ->and($sealed())->toBe($before)
        ->and(DraftRevisions::stored($foreign, $theirs))->toHaveCount(1)
        ->and(Issuing::run($this->company, Issuing::action($this->company, $neighbour))->data['number'])->toBe($first + 1);

    $versions = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('documents')->orderBy('id')->pluck('version', 'id')->all());
    $once = $versions();
    expect(($this->ok)(new ErasePerson($this->jana))['erased'])->toBeFalse()
        ->and($versions())->toBe($once);
});

it('karta vystavení nad konceptem se stáhne a vyprázdní, i když nese jen ID smazaného konceptu, a nic nevystaví', function () {
    $job = Jobs::create($this->company, $this->jana);
    ($this->ok)(SendQuote::direct($quote = (string) ($this->ok)(new CreateQuote($job, Quotes::content('Přijatá nabídka')))['quote_id'], 1));
    Quotes::setState($this->company, $quote, Quote::ACCEPTED);
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::draft($this->company, $invoice);
    $creditCustomer = Jobs::load($this->company, (string) DocumentDrafts::load($this->company, $invoice)->job_id)->customer_person_id;
    $cards = [
        ($this->issueCard)(($this->draft)($job, 'Přijatá nabídka')),
        ($this->raise)(...array_values(CreditNotes::card($credit))),
    ];
    $kept = ($this->issueCard)(($this->draft)(Jobs::create($this->company, $this->petr), 'Práce Malého'));
    foreach ($cards as $card) {
        expect(($this->card)($card))->toMatchArray([0 => ProposalStatus::Pending])->and(($this->card)($card)[1])->not->toBe('');
    }
    $sign = fn (string $card): DeviceSignature => new DeviceSignature(Proposals::load($this->company, $card)->payload_hash, Issuing::SIGNED);
    $before = array_map($sign, $cards);

    ($this->ok)(new ErasePerson($this->jana));
    ($this->ok)(new ErasePerson($creditCustomer));

    foreach ($cards as $i => $card) {
        expect(($this->card)($card))->toBe([ProposalStatus::Withdrawn, ''])
            // Podpis karty, jak ji telefon ukázal před výmazem, i podpis dnešního prázdného obsahu.
            ->and(Proposals::answer($this->company, $this->tradesman, $card, ['decision' => 'approve'], $before[$i])->rejectionCode(''))->toBe('payload_changed')
            ->and(Proposals::answer($this->company, $this->tradesman, $card, ['decision' => 'approve'], $sign($card))->rejectionCode(''))->toBe('already_decided');
    }
    expect(($this->card)($kept)[0])->toBe(ProposalStatus::Pending)
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::ACCEPTED)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('documents')->where('state', 'issued')->pluck('id')->all()))->toBe([$invoice])
        ->and(CompanyActions::count($this->company, 'documents'))->toBe(2);
});

it('koncept u zakázky, kde je vymazaný jen kontaktní osobou, zůstane', function () {
    $job = Jobs::create($this->company, $this->petr);
    ($this->ok)(new AddJobContact($job, $this->jana));
    ($this->draft)($job, 'Práce Malého');

    ($this->ok)(new ErasePerson($this->jana));

    expect(documentLineNames($this))->toBe(['Práce Malého']);
});

it('u zakázky přepsané na jiného zákazníka zmizí jen koncept, který se od té doby nepřepsal, a jeho karty', function () {
    $cards = [];
    foreach (['nedotčený', 'upravený'] as $what) {
        $draft = ($this->draft)($job = Jobs::create($this->company, $this->jana), "Pro Horákovou {$what}");
        $cards[$what] = [($this->issueCard)($draft)];
        ($this->move)($job, $this->petr);
        if ($what === 'upravený') {
            ($this->write)($draft, 'Pro Malého');
        }
        $cards[$what][] = ($this->issueCard)($draft);
    }
    $assigned = ($this->direct)($this->jana, 'Přímo pro Horákovou');
    ($this->ok)(new AssignDocumentToJob($assigned, $job = Jobs::create($this->company, $this->jana)));
    ($this->move)($job, $this->petr);

    ($this->ok)(new ErasePerson($this->jana));

    expect(documentLineNames($this))->toBe(['Pro Malého'])
        ->and(CompanyActions::count($this->company, 'documents'))->toBe(1)
        ->and(($this->card)($cards['nedotčený'][0]))->toBe([ProposalStatus::Withdrawn, ''])
        ->and(($this->card)($cards['nedotčený'][1]))->toBe([ProposalStatus::Withdrawn, ''])
        ->and(($this->card)($cards['upravený'][0])[1])->toBe('')
        ->and(($this->card)($cards['upravený'][1])[0])->toBe(ProposalStatus::Pending);
});

it('u zakázky, která k vymazanému přešla od jiného zákazníka, zmizí i koncept psaný před přechodem', function () {
    $job = Jobs::create($this->company, $this->petr);
    // Zakázka založená omylem na Petra: položka jmenuje Janu, ještě než jí zakázka patří.
    $card = ($this->issueCard)(($this->draft)($job, 'Koupelna u Horákové'));
    $assigned = ($this->direct)($this->petr, 'Přímo pro Malého');
    ($this->ok)(new AssignDocumentToJob($assigned, $job));
    ($this->direct)($this->petr, 'Jiná práce Malého');
    ($this->move)($job, $this->jana);

    ($this->ok)(new ErasePerson($this->jana));

    expect(documentLineNames($this))->toBe(['Jiná práce Malého'])
        ->and(CompanyActions::count($this->company, 'documents'))->toBe(1)
        ->and(($this->card)($card))->toBe([ProposalStatus::Withdrawn, '']);
});

it('koncept psaný pro vymazaného a vystavený až novému zákazníkovi zůstane i s jeho kartou', function () {
    $draft = ($this->draft)($job = Jobs::create($this->company, $this->jana), 'Práce');
    ($this->move)($job, $this->petr);
    $card = ($this->issueCard)($draft);
    expect(Issuing::run($this->company, Issuing::action($this->company, $draft))->ok())->toBeTrue();
    $before = ($this->card)($card);

    ($this->ok)(new ErasePerson($this->jana));

    expect(documentLineNames($this))->toBe(['Práce'])
        ->and($before[1])->not->toBe('')
        ->and(($this->card)($card))->toBe($before);
});

it('po výmazu nový koncept faktury k zakázce ani na člověka nevznikne, koncept dobropisu k vystavené faktuře ano', function () {
    $job = Jobs::create($this->company, $this->jana);
    $issued = ($this->draft)($job, 'Vystavená');
    expect(Issuing::run($this->company, Issuing::action($this->company, $issued))->ok())->toBeTrue();
    ($this->ok)(new ErasePerson($this->jana));

    foreach ([new CreateDocumentDraft($job, InvoiceType::NAME), CreateDocumentDraft::forPerson($this->jana, InvoiceType::NAME)] as $action) {
        expect(CompanyActions::run($this->company, $action)->rejectionCode(''))->toBe(UnmergedPerson::ERASED);
    }
    ($this->ok)(new CreateDocumentDraft($job, CreditNoteType::NAME, $issued));

    expect(CompanyActions::count($this->company, 'documents'))->toBe(2);
});
