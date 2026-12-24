<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Drawer\Records\Agreements\AgreementsRecordKind;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Rules\Actions\EndRule;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Snímek v paměti nástrojů zastará i změnou navázaného záznamu (#1717, review #2352 B1, S1 až S3): událost se zapisuje
 * na jiné ID než záznam, který Bára četla, a typ události říká, že mění i ten (`ChangesLinkedRecord`). Faktura scény je
 * na 2 375 Kč. „Teď“ je pondělí 23. 11. 2026 10:00 v pásmu firmy, změna přijde v 10:02 a další zpráva v 10:04.
 * Model se nevolá, fake.
 *
 * | Co Bára četla | Co se pak stalo | Výsledek v paměti |
 * |---|---|---|
 * | výpis faktur (zbývá 2 375 Kč) | nic | beze značky, doslova |
 * | výpis faktur | platba na fakturu (událost platby) | dřívější stav |
 * | výpis faktur po platbě | storno té platby (událost platby) | dřívější stav |
 * | výpis faktur | vystavený dobropis k faktuře (událost dobropisu) | dřívější stav |
 * | výpis faktur | platba na jinou fakturu | výpis nese obě faktury: dřívější stav |
 * | čtení jedné faktury | platba na jinou fakturu | beze značky |
 * | výsledek `record_payment` („Na dokladu zbývá zaplatit…“) | další platba téhož dokladu | dřívější stav |
 * | výpis pamětí | oprava paměti (událost nové paměti se `supersedes_id`) | dřívější stav |
 * | výpis dohod, hledání dohod (řádek je verze dohody) | konec dohody (událost dohody) | dřívější stav |
 * | čtení zakázky s konceptem faktury | úprava položek, vystavení nebo smazání konceptu | dřívější stav |
 * | čtení zakázky bez konceptu | vznikne koncept faktury zakázky | dřívější stav |
 * | čtení zakázky bez konceptu | přiřadí se k ní koncept faktury vedený na zákazníka | dřívější stav |
 * | čtení zakázky s konceptem (navázaná událost je novější než vlastní) | přejmenování zakázky (vlastní událost) | dřívější stav |
 * | čtení zakázky, `get_person_contact` (nesou dohodu jen pro zákazníka) | konec té dohody | dřívější stav |
 * | čtení zakázky | konec dohody jiného zákazníka | beze značky |
 * | výsledek `propose_invoice` („je už vyfakturováno…“) s čekající kartou | dobropis, další faktura zakázky nebo koncept přiřazený k zakázce | dřívější stav |
 * | výsledek `propose_invoice` | nic | beze značky |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->job = DocumentDrafts::job($this->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu');
    Turns::drainEvents();
});

/** Vystavená faktura na `$payable` haléřů u zakázky `$job` (bez ní u zakázky scény). */
function linkedInvoice(mixed $test, int $payable = 237500, ?string $job = null): string
{
    $id = DocumentDrafts::create($test->company, job: $job ?? $test->job);
    expect(CompanyActions::run($test->company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();

    return $id;
}

/** Platba `$amount` haléřů na doklad `$document` zapsaná řemeslníkem scény; vrátí její ID. */
function linkedPayment(mixed $test, string $document, int $amount): string
{
    $result = CompanyActions::run($test->company, new RecordManualPayment($document, $amount), actor: $test->scene->tradesman());
    expect($result->ok())->toBeTrue((string) $result->reason);

    return (string) $result->data['payment_id'];
}

/** Řemeslník napíše a Bára zavolá `$read`; vrátí výsledek volání `$tool`, jak ho paměť uložila. Pak je 10:02. */
function linkedRead(mixed $test, string $tool, array $input): string
{
    ToolMemories::say($test->scene, 'Podívej se na to.', Reply::withToolCall($tool, $input, id: 'call_read'));
    TimeTravel::to($test, '2026-11-23 10:02');

    return (string) collect(ToolMemories::records($test->company))->firstWhere('tool_name', $tool)?->result;
}

/** Konzumenti logu doběhnou a v 10:04 přijde další zpráva; vrátí výsledek volání `$tool` z paměti v systému tahu. */
function linkedRemembered(mixed $test, string $tool): string
{
    app(EventConsumers::class)->run();
    Turns::drainEvents();
    TimeTravel::to($test, '2026-11-23 10:04');
    $remembered = null;
    ToolMemories::say($test->scene, 'A jak je to teď?', function (Prompt $prompt) use (&$remembered, $tool): Reply {
        $remembered = ToolMemories::remembered($prompt, $tool)['result'];

        return Reply::withText('Podívám se.');
    });

    return (string) $remembered;
}

it('výpis faktur beze změny se přehraje doslova, beze značky', function () {
    linkedInvoice($this);
    $listed = linkedRead($this, ListRecordsTool::NAME, ['kind' => InvoicesRecordKind::NAME]);

    expect($listed)->toContain('2 375 Kč')
        ->and(linkedRemembered($this, ListRecordsTool::NAME))->toBe($listed);
});

it('výpis faktur zastará platbou, stornem platby i dobropisem: zůstatek faktury se změnil událostí jiného záznamu', function (string $change) {
    $invoice = linkedInvoice($this);
    $paid = $change === 'storno' ? linkedPayment($this, $invoice, 100000) : null;
    $listed = linkedRead($this, ListRecordsTool::NAME, ['kind' => InvoicesRecordKind::NAME]);

    $changed = match ($change) {
        'platba' => linkedPayment($this, $invoice, 100000) !== '',
        'storno' => CompanyActions::run($this->company, new ReversePayment((string) $paid), actor: $this->scene->tradesman())->ok(),
        'dobropis' => CompanyActions::run($this->company, new IssueDocumentContent(DocumentDrafts::create($this->company, CreditNoteType::NAME, $this->job, $invoice), lumpSum: 50000))->ok(),
    };

    expect($changed)->toBeTrue()
        ->and($listed)->toContain('Kč')
        ->and(linkedRemembered($this, ListRecordsTool::NAME))->toBe(ToolMemoryBlock::STALE.$listed);
})->with(['platba', 'storno', 'dobropis']);

it('platba na jinou fakturu: výpis s oběma fakturami zastará, čtení té první ne', function () {
    $first = linkedInvoice($this);
    $second = linkedInvoice($this, 120000);
    BlindFake::knows($first, 'faktura z výpisu v téže zprávě');
    ToolMemories::say($this->scene, 'Co mi kdo dluží?',
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => InvoicesRecordKind::NAME], id: 'call_list'),
        Reply::withToolCall(GetRecordTool::NAME, ['address' => InvoicesRecordKind::NAME.'/'.$first], id: 'call_read'));
    $read = (string) collect(ToolMemories::records($this->company))->firstWhere('tool_name', GetRecordTool::NAME)?->result;
    TimeTravel::to($this, '2026-11-23 10:02');

    linkedPayment($this, $second, 50000);
    app(EventConsumers::class)->run();
    Turns::drainEvents();
    TimeTravel::to($this, '2026-11-23 10:04');
    $model = ToolMemories::say($this->scene, 'A jak je to teď?', Reply::withText('Podívám se.'));

    expect($read)->toContain($first)
        ->and(ToolMemories::remembered($model->prompts()[0], ListRecordsTool::NAME)['result'])->toStartWith(ToolMemoryBlock::STALE)
        ->and(ToolMemories::remembered($model->prompts()[0], GetRecordTool::NAME)['result'])->toBe($read);
});

it('výsledek record_payment se zůstatkem dokladu zastará další platbou, stornem dřívější platby i dobropisem téhož dokladu', function (string $change) {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    $invoice = linkedInvoice($this);
    $earlier = linkedPayment($this, $invoice, 10000);
    $recorded = linkedRead($this, RecordPaymentTool::NAME, ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $this->job]);

    $changed = match ($change) {
        'platba' => linkedPayment($this, $invoice, 50000) !== '',
        'storno' => CompanyActions::run($this->company, new ReversePayment($earlier), actor: $this->scene->tradesman())->ok(),
        'dobropis' => CompanyActions::run($this->company, new IssueDocumentContent(DocumentDrafts::create($this->company, CreditNoteType::NAME, $this->job, $invoice), lumpSum: 50000))->ok(),
    };

    expect($changed)->toBeTrue()
        ->and($recorded)->toContain('Na dokladu zbývá zaplatit 1 275 Kč.')
        ->and(linkedRemembered($this, RecordPaymentTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with(['platba', 'storno', 'dobropis']);

it('výsledek record_payment bez další změny dokladu zůstane beze značky', function () {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    linkedInvoice($this);
    $recorded = linkedRead($this, RecordPaymentTool::NAME, ['document_number' => null, 'amount' => 1000, 'another_instalment' => false, 'job_id' => $this->job]);

    expect($recorded)->toContain('Na dokladu zbývá zaplatit 1 375 Kč.')
        ->and(linkedRemembered($this, RecordPaymentTool::NAME))->not->toStartWith(ToolMemoryBlock::STALE);
});

it('výpis pamětí zastará opravou paměti: událost patří nové paměti a nese, kterou nahradila', function () {
    $memory = Memories::id(Memories::remember($this->company, 'Hodinovka je 650 Kč.'));
    $listed = linkedRead($this, ListRecordsTool::NAME, ['kind' => MemoriesRecordKind::NAME]);

    expect(Memories::remember($this->company, 'Hodinovka je 700 Kč.', supersedes: $memory)->ok())->toBeTrue();

    expect($listed)->toContain('650 Kč')
        ->and(linkedRemembered($this, ListRecordsTool::NAME))->toBe(ToolMemoryBlock::STALE.$listed);
});

it('výpis pamětí nezastará, když si Bára zapamatuje něco dalšího', function () {
    Memories::remember($this->company, 'Hodinovka je 650 Kč.');
    $listed = linkedRead($this, ListRecordsTool::NAME, ['kind' => MemoriesRecordKind::NAME]);

    expect(Memories::remember($this->company, 'V pátek končí ve dvě.')->ok())->toBeTrue();

    expect($listed)->toContain('650 Kč')
        ->and(linkedRemembered($this, ListRecordsTool::NAME))->toBe($listed);
});

it('dohoda ukončená po výpisu nebo hledání: řádek je verze dohody, události patří dohodě', function (string $tool, array $input) {
    $version = Rules::id(Rules::agree($this->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $read = linkedRead($this, $tool, $input);

    expect(CompanyActions::run($this->company, new EndRule($version), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    expect($read)->toContain($version)
        ->and(linkedRemembered($this, $tool))->toBe(ToolMemoryBlock::STALE.$read);
})->with([
    'výpis' => [ListRecordsTool::NAME, ['kind' => AgreementsRecordKind::NAME]],
    'hledání' => [SearchRecordsTool::NAME, ['query' => 'vykám', 'kinds' => [AgreementsRecordKind::NAME]]],
]);

it('čtení zakázky s konceptem faktury zastará úpravou položek, vystavením i smazáním konceptu', function (string $change) {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()], DocumentDrafts::create($this->company, job: $this->job));
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    $changed = match ($change) {
        'úprava' => Issuing::draft($this->company, [Issuing::freeRow(150000)], $draft) === $draft,
        'vystavení' => CompanyActions::run($this->company, new IssueDocumentContent($draft))->ok(),
        'smazání' => CompanyActions::run($this->company, new DeleteDocumentDraft($draft, DocumentDrafts::load($this->company, $draft)->version))->ok(),
    };

    expect($changed)->toBeTrue()
        ->and($read)->toContain('"invoice_draft"')->toContain($draft)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
})->with(['úprava', 'vystavení', 'smazání']);

it('čtení zakázky bez konceptu zastará, když koncept faktury zakázky vznikne', function () {
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    DocumentDrafts::create($this->company, job: $this->job);

    expect($read)->toContain($this->job)->not->toContain('"invoice_draft"')
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
});

it('čtení zakázky s konceptem zastará i jejím přejmenováním: vlastní událost novější než navázaná rozhoduje', function () {
    DocumentDrafts::create($this->company, job: $this->job);
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    expect(CompanyActions::run($this->company, new RenameJob($this->job, 'Koupelna po přejmenování', Jobs::load($this->company, $this->job)->version), actor: $this->scene->tradesman())->ok())->toBeTrue();

    expect($read)->toContain('"invoice_draft"')
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
});

/** Koncept faktury vedený na zákazníka zakázky scény, bez zakázky; vrátí jeho ID. */
function linkedPersonDraft(mixed $test): string
{
    DocumentDrafts::withDocumentDetails($test->company);
    $created = CompanyActions::run($test->company, CreateDocumentDraft::forPerson(Jobs::load($test->company, $test->job)->customer_person_id, InvoiceType::NAME));

    return CompanyActions::string($created->data['document_id'] ?? null, 'Koncept na člověka nevznikl.');
}

it('čtení zakázky bez konceptu zastará, když se k ní přiřadí koncept faktury vedený na zákazníka', function () {
    $draft = linkedPersonDraft($this);
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    $assigned = CompanyActions::run($this->company, new AssignDocumentToJob($draft, $this->job));

    expect($assigned->ok())->toBeTrue((string) $assigned->reason)
        ->and($read)->toContain($this->job)->not->toContain('"invoice_draft"')
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
});

it('čtení zakázky i kontakt člověka zastarají koncem dohody, kterou nesou vloženou', function (string $tool) {
    $customer = Jobs::load($this->company, $this->job)->customer_person_id;
    BlindFake::knows($customer, 'zákazník zakázky z přípravy testu');
    $version = Rules::id(Rules::agree($this->company, 'free', 'person', $customer, 'Panu Novákovi účtuji 650 Kč na hodinu.'));
    $read = linkedRead($this, $tool, $tool === GetRecordTool::NAME ? ['address' => JobsRecordKind::NAME.'/'.$this->job] : ['name' => 'Jan Novák', 'person_id' => $customer]);

    expect(CompanyActions::run($this->company, new EndRule($version), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    expect($read)->toContain('650 Kč')->toContain(AgreementsRecordKind::NAME.'/'.$version)
        ->and(linkedRemembered($this, $tool))->toBe(ToolMemoryBlock::STALE.$read);
})->with([GetRecordTool::NAME, PersonContactTool::NAME]);

it('čtení zakázky nezastará koncem dohody jiného zákazníka', function () {
    $other = People::create($this->company, 'Petr Svoboda', '777299001');
    $version = Rules::id(Rules::agree($this->company, 'free', 'person', $other, 'Panu Svobodovi účtuji 700 Kč na hodinu.'));
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    expect(CompanyActions::run($this->company, new EndRule($version), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    expect($read)->toContain($this->job)->not->toContain('700 Kč')
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe($read);
});

/** Bára navrhne další fakturu zakázky, která už jednu vystavenou má; vrátí první fakturu a výsledek `propose_invoice` z paměti. */
function linkedProposal(mixed $test): array
{
    // Příkazy karet si ověřovač podpisů berou při prvním použití registru: falešný napřed, registr znovu.
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    $invoice = linkedInvoice($test);
    CompanyActions::run($test->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$test->company->id]));
    $line = ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null];

    return [$invoice, linkedRead($test, ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $test->job, 'name' => null, 'person_id' => null, 'quote_id' => null,
        'without_job' => false, 'lines' => [$line], 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null])];
}

it('výsledek propose_invoice s větou o vyfakturovaném zastará dobropisem, další fakturou zakázky i přiřazením konceptu k ní (výsledek zákazníka nehlídá, jen zakázku)', function (string $change) {
    [$invoice, $proposed] = linkedProposal($this);

    $changed = match ($change) {
        'dobropis' => CompanyActions::run($this->company, new IssueDocumentContent(DocumentDrafts::create($this->company, CreditNoteType::NAME, $this->job, $invoice), lumpSum: 50000))->ok(),
        'další faktura' => CompanyActions::run($this->company, new IssueDocumentContent(DocumentDrafts::create($this->company, job: $this->job), lumpSum: 100000))->ok(),
        'přiřazený koncept' => CompanyActions::run($this->company, new AssignDocumentToJob(linkedPersonDraft($this), $this->job))->ok(),
    };

    expect($changed)->toBeTrue()
        ->and($proposed)->toContain('je už vyfakturováno')
        ->and(linkedRemembered($this, ProposeInvoiceTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with(['dobropis', 'další faktura', 'přiřazený koncept']);

it('výsledek propose_invoice beze změny zakázky zůstane beze značky', function () {
    [, $proposed] = linkedProposal($this);

    expect($proposed)->toContain('je už vyfakturováno')
        ->and(linkedRemembered($this, ProposeInvoiceTool::NAME))->not->toStartWith(ToolMemoryBlock::STALE);
});
