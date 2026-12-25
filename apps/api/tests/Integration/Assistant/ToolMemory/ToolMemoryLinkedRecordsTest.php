<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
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
use App\Domain\Drawer\Records\Jobs\Sentences\WaitingOnCustomer\WaitingOnCustomerSentence;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Events\EventConsumers;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Rules\Actions\EndRule;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;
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
 * | výsledek `propose_invoice` s nerozhodnutou účtenkou zakázky (2 000 Kč) | oprava, přeřazení nebo zrušení nákladu, částka podle účtenky, odpojený doklad (#2384) | dřívější stav a není oporou částky |
 * | výsledek `propose_invoice` s nerozhodnutou účtenkou zakázky | oprava nákladu jiné zakázky | beze značky, dál opora |
 * | čtení zakázky | nabídka odejde, zákazník ji přijme nebo odmítne, řemeslník ji stáhne (#2384) | dřívější stav |
 * | čtení zakázky s přijatou nabídkou a vyfakturovanou částkou | vystaví se dobropis nebo další faktura, koncept už byl | dřívější stav |
 * | čtení zakázky | termín se nabídne, potvrdí, odmítne, zruší nebo skončí (#2384) | dřívější stav |
 * | čtení zakázky, kde nabídka čeká na zákazníka | odmítnutí nabídky | dřívější stav a není oporou odpovědi |
 * | čtení zakázky | odmítnutá nabídka a nový termín jiné zakázky | beze značky |
 * | čtení zákazníka, výpis zakázek, `propose_invoice` (nesou zakázku) | nový termín té zakázky | dřívější stav |
 * | výpis faktur, čtení nabídky (zakázku jen jmenují) | nový termín té zakázky | beze značky |
 * | čtení člověka | sloučí se do jiného (událost nese výsledný) | dřívější stav |
 * | čtení člověka (počet a seznam zakázek) | založí se mu zakázka, nebo na něj zakázka přejde (#2384) | dřívější stav |
 * | čtení člověka, jehož nejstarší zakázka se do seznamu nevešla | ta zakázka přejde na jiného | dřívější stav |
 * | čtení člověka | založí se zakázka jiného a přejde na někoho třetího | beze značky |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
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

/** Konzumenti logu doběhnou a v 10:04 (nebo v `$at`) přijde další zpráva; vrátí výsledek volání `$tool` z paměti v systému tahu. */
function linkedRemembered(mixed $test, string $tool, string $at = '2026-11-23 10:04'): string
{
    app(EventConsumers::class)->run();
    Turns::drainEvents();
    TimeTravel::to($test, $at);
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

/**
 * Náklad z věty za 2 000 Kč u zakázky `$job` s doloženou účtenkou na 2 100 Kč, o jehož přeúčtování řemeslník nerozhodl.
 *
 * @return array{string, string} ID nákladu a fotky
 */
function linkedReceipt(mixed $test, string $job): array
{
    $photo = app(Files::class)->storeTrusted(Actor::system($test->company->id), FileFixtures::stream(FileFixtures::png((string) Str::uuid7())), 'company', $test->company->id, 'communication');
    $cost = CompanyActions::string(linkedCostAction($test, new RecordCost(CostOrigin::Spoken, null, $job, null, '2026-11-20', 200000, 'CZK', null, [], 'materiál na koupelnu'))->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    expect(linkedCostAction($test, new AttachCostReceipt($cost, $photo, 210000, 'CZK', 200000, 'CZK'))->ok())->toBeTrue();

    return [$cost, $photo];
}

/** Akce nad nákladem za řemeslníka scény (náklady zapisuje jen vlastník). */
function linkedCostAction(mixed $test, Action $action): Result
{
    return CompanyActions::run($test->company, $action, actor: $test->scene->tradesman());
}

it('výsledek propose_invoice s částkou nerozhodnuté účtenky zastará změnou nákladu a přestane být oporou částky', function (Closure $change) {
    // Mění se druhá ze dvou vypsaných účtenek: hlídají se všechny.
    linkedReceipt($this, $this->job);
    [$cost, $photo] = linkedReceipt($this, $this->job);
    [, $proposed] = linkedProposal($this);
    $before = linkedSupport($this);

    $changed = linkedCostAction($this, $change($this, $cost, $photo));

    expect($changed->ok())->toBeTrue((string) $changed->reason)
        ->and($proposed)->toContain("za 2 000 Kč (costs/{$cost})")
        ->and($before)->toBe([ProposeInvoiceTool::NAME])
        ->and(linkedSupport($this))->toBe([])
        ->and(linkedRemembered($this, ProposeInvoiceTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
})->with([
    'opravená částka' => [fn (mixed $test, string $cost): Action => new CorrectCost($cost, 2, 250000)],
    'jen náklad' => [fn (mixed $test, string $cost): Action => new CorrectCost($cost, 2, costOnly: true)],
    'jiná zakázka' => [fn (mixed $test, string $cost): Action => new CorrectCost($cost, 2, jobId: $test->scene->jobId)],
    'zrušený náklad' => [fn (mixed $test, string $cost): Action => new CancelCost($cost)],
    'částka podle účtenky' => [fn (mixed $test, string $cost, string $photo): Action => new CorrectCostFromReceipt($photo, (string) Str::uuid7())],
    'odpojený doklad' => [fn (mixed $test, string $cost, string $photo): Action => new DetachCostReceipt($photo)],
]);

it('výsledek propose_invoice nezastará opravou nákladu jiné zakázky', function () {
    linkedReceipt($this, $this->job);
    [$other] = linkedReceipt($this, $this->scene->jobId);
    [, $proposed] = linkedProposal($this);

    expect(linkedCostAction($this, new CorrectCost($other, 2, 250000))->ok())->toBeTrue()
        ->and($proposed)->toContain('za 2 000 Kč (costs/')->not->toContain($other)
        ->and(linkedSupport($this))->toBe([ProposeInvoiceTool::NAME])
        ->and(linkedRemembered($this, ProposeInvoiceTool::NAME))->not->toStartWith(ToolMemoryBlock::STALE);
});

/** Nabídka zakázky scény odeslaná zákazníkovi; vrátí její ID. */
function linkedSentQuote(mixed $test): string
{
    $quote = linkedQuoteDraft($test);
    expect(Quotes::run($test->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    return $quote;
}

/** Koncept nabídky zakázky scény; vrátí jeho ID. */
function linkedQuoteDraft(mixed $test): string
{
    return CompanyActions::string(CompanyActions::run($test->company, new CreateQuote($test->scene->jobId, Quotes::content()))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
}

/** Zákazník scény odpoví na odeslanou verzi nabídky `$quote` akcí `$answer`. */
function linkedQuoteAnswer(mixed $test, string $quote, string $answer): bool
{
    return app(Actions::class)->run($test->scene->customer(), new $answer($quote, Quotes::revision($test->company, $quote)->id))->ok();
}

/** Bára přečte zakázku scény; vrátí výsledek čtení. */
function linkedJobRead(mixed $test): string
{
    BlindFake::knows($test->scene->jobId, 'zakázka scény z přípravy testu');
    Turns::drainEvents();

    return linkedRead($test, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$test->scene->jobId]);
}

// Stav zakázky se v žádném řádku nemění (u odeslané a přijaté je to druhá nabídka), jinak by čtení zastaralo už jím.
it('čtení zakázky zastará, když nabídka odejde, zákazník ji přijme nebo odmítne, nebo ji řemeslník stáhne', function (Closure $prepare, Closure $change) {
    $quote = $prepare($this);
    $status = Jobs::load($this->company, $this->scene->jobId)->status;
    $read = linkedJobRead($this);

    expect($change($this, $quote))->toBeTrue()
        ->and(Jobs::load($this->company, $this->scene->jobId)->status)->toBe($status)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
})->with([
    'odeslaná' => [
        function (mixed $test): string {
            linkedSentQuote($test);

            return linkedQuoteDraft($test);
        },
        fn (mixed $test, string $quote): bool => Quotes::run($test->company, SendQuote::direct($quote, 1))->ok(),
    ],
    'přijatá' => [
        function (mixed $test): string {
            expect(linkedQuoteAnswer($test, linkedSentQuote($test), AcceptQuote::class))->toBeTrue();

            return linkedSentQuote($test);
        },
        fn (mixed $test, string $quote): bool => linkedQuoteAnswer($test, $quote, AcceptQuote::class),
    ],
    'odmítnutá' => [linkedSentQuote(...), fn (mixed $test, string $quote): bool => linkedQuoteAnswer($test, $quote, DeclineQuote::class)],
    'stažená' => [linkedSentQuote(...), fn (mixed $test, string $quote): bool => Quotes::run($test->company, new WithdrawQuote($quote, 2))->ok()],
]);

it('čtení zakázky s vyfakturovanou částkou zastará vystavením dobropisu i další faktury', function (string $type, int $payable, string $amount, int $invoices) {
    $quote = CompanyActions::string(CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content()))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    Quotes::setState($this->company, $quote, Quote::ACCEPTED);
    $invoice = linkedInvoice($this);
    // Koncept je tu už před čtením: čtení tak zastará vystavením, ne založením konceptu.
    $draft = $type === CreditNoteType::NAME ? DocumentDrafts::create($this->company, $type, $this->job, $invoice) : DocumentDrafts::create($this->company, job: $this->job);
    Turns::drainEvents();
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    expect(CompanyActions::run($this->company, new IssueDocumentContent($draft, lumpSum: $payable))->ok())->toBeTrue();

    $now = CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->readForModel(JobsRecordKind::NAME.'/'.$this->job, $this->scene->tradesman()));
    expect($read)->toContain('"already_invoiced":{"after_credit_notes":"2 375 Kč","issued_invoices":1}')
        ->and($now['already_invoiced'] ?? null)->toBe(['after_credit_notes' => $amount, 'issued_invoices' => $invoices])
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
})->with([
    'dobropis' => [CreditNoteType::NAME, -50000, '1 875 Kč', 1],
    'další faktura' => [InvoiceType::NAME, 50000, '2 875 Kč', 2],
]);

it('čtení zakázky zastará, když se termín nabídne, potvrdí, odmítne nebo zruší', function (?string $prepared, Closure $change) {
    $slot = Appointments::slot('2026-11-25 10:00');
    $appointment = match ($prepared) {
        'nabídnutý' => $this->scene->held($this->scene->tradesman(), $slot),
        'domluvený' => $this->scene->agreed($slot),
        null => '',
    };
    $read = linkedJobRead($this);

    expect($change($this->scene, $appointment)->ok())->toBeTrue()
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
})->with([
    'nabídne' => [null, fn (Appointments $scene) => $scene->hold($scene->tradesman(), Appointments::slot('2026-11-25 10:00'))],
    'potvrdí' => ['nabídnutý', fn (Appointments $scene, string $id) => $scene->confirm($scene->customer(), $id)],
    'odmítne' => ['nabídnutý', fn (Appointments $scene, string $id) => $scene->decline($scene->customer(), $id)],
    'zruší' => ['domluvený', fn (Appointments $scene, string $id) => $scene->cancel($scene->tradesman(), $id)],
]);

it('čtení zakázky zastará koncem termínu: přibyla proběhlá návštěva', function () {
    $this->scene->agreed(Appointments::slot('2026-11-23 12:00'));
    $read = linkedJobRead($this);
    TimeTravel::to($this, '2026-11-23 13:10');

    Appointments::timers();

    expect($this->scene->events('appointment.ended'))->toHaveCount(1)
        ->and(linkedRemembered($this, GetRecordTool::NAME, '2026-11-23 13:12'))->toBe(ToolMemoryBlock::STALE.$read);
});

/**
 * Nástroje, o jejichž dřívější výsledek se smí opřít odpověď v tahu, který začíná teď (`ToolMemory::unchangedIn()`).
 *
 * @return list<string>
 */
function linkedSupport(mixed $test): array
{
    $turn = new AssistantTurn((string) Str::uuid7(), $test->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $test->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    return CompanyContext::run($test->company->id, function () use ($turn): array {
        $block = app(ToolMemory::class)->for($turn, app(TurnModes::class)->of(AssistantMode::Tradesman));

        return array_map(fn (ToolRecord $record): string => $record->tool_name, app(ToolMemory::class)->unchangedIn($turn, ToolMemories::promptWith($block)));
    });
}

it('„čeká se na zákazníka“ z dřívějšího čtení zakázky po odmítnutí nabídky není oporou odpovědi', function () {
    $quote = linkedSentQuote($this);
    $read = linkedJobRead($this);
    $before = linkedSupport($this);

    expect(linkedQuoteAnswer($this, $quote, DeclineQuote::class))->toBeTrue();

    expect($read)->toContain(WaitingOnCustomerSentence::NAME)
        ->and($before)->toBe([GetRecordTool::NAME])
        ->and(linkedSupport($this))->toBe([]);
});

it('čtení zakázky nezastará odmítnutou nabídkou ani novým termínem jiné zakázky', function () {
    $quote = linkedSentQuote($this);
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => JobsRecordKind::NAME.'/'.$this->job]);

    expect(linkedQuoteAnswer($this, $quote, DeclineQuote::class))->toBeTrue()
        ->and($this->scene->hold($this->scene->tradesman(), Appointments::slot('2026-11-25 10:00'))->ok())->toBeTrue()
        ->and($read)->toContain($this->job)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe($read);
});

it('nový termín zakázky označí i další výsledky, které zakázku nesou; ty, které ji jen jmenují, ne', function (Closure $call, bool $stale) {
    // Zákazník téhle zakázky má jméno, bez něj fakturu vystavit nejde.
    $this->scene = new Appointments($this->company, $this->scene->workerId, Jobs::load($this->company, $this->job)->customer_person_id, $this->job);
    [$tool, $input] = $call($this);
    $read = linkedRead($this, $tool, $input);

    expect($this->scene->hold($this->scene->tradesman(), Appointments::slot('2026-11-25 10:00'))->ok())->toBeTrue()
        ->and($read)->not->toBe('')
        ->and(linkedRemembered($this, $tool))->toBe(($stale ? ToolMemoryBlock::STALE : '').$read);
})->with([
    'výpis zakázek' => [fn (mixed $test): array => [ListRecordsTool::NAME, ['kind' => JobsRecordKind::NAME]], true],
    'čtení zákazníka' => [function (mixed $test): array {
        BlindFake::knows($test->scene->customerId, 'zákazník scény z přípravy testu');

        return [GetRecordTool::NAME, ['address' => PeopleRecordKind::NAME.'/'.$test->scene->customerId]];
    }, true],
    'výpis faktur' => [function (mixed $test): array {
        linkedInvoice($test, job: $test->scene->jobId);

        return [ListRecordsTool::NAME, ['kind' => InvoicesRecordKind::NAME]];
    }, false],
    'čtení nabídky' => [function (mixed $test): array {
        $quote = linkedSentQuote($test);
        BlindFake::knows($quote, 'nabídka z přípravy testu');

        return [GetRecordTool::NAME, ['address' => QuotesRecordKind::NAME.'/'.$quote]];
    }, false],
]);

it('výsledek propose_invoice zastará i novým termínem téže zakázky', function () {
    [, $proposed] = linkedProposal($this);
    $scene = new Appointments($this->company, $this->scene->workerId, Jobs::load($this->company, $this->job)->customer_person_id, $this->job);

    expect($scene->hold($scene->tradesman(), Appointments::slot('2026-11-25 10:00'))->ok())->toBeTrue()
        ->and($proposed)->toContain('je už vyfakturováno')
        ->and(linkedRemembered($this, ProposeInvoiceTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
});

it('čtení člověka zastará jeho sloučením do jiného: událost sloučení patří výslednému', function () {
    $from = People::create($this->company, 'Honza Novák', '777299002');
    $into = People::create($this->company, 'Jan Novák', '777299003');
    BlindFake::knows($from, 'člověk z přípravy testu');
    $read = linkedRead($this, GetRecordTool::NAME, ['address' => PeopleRecordKind::NAME.'/'.$from]);

    People::merge($this->company, $from, $into);

    expect($read)->toContain($from)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
});

/** Bára přečte člověka `$person`; vrátí výsledek čtení. */
function linkedPersonRead(mixed $test, string $person): string
{
    BlindFake::knows($person, 'člověk z přípravy testu');

    return linkedRead($test, GetRecordTool::NAME, ['address' => PeopleRecordKind::NAME.'/'.$person]);
}

/** Zakázka `$job` přejde na zákazníka `$person`. */
function linkedCustomerChange(mixed $test, string $job, string $person): bool
{
    return CompanyActions::run($test->company, new ChangeJobCustomer($job, $person, Jobs::load($test->company, $job)->version))->ok();
}

it('čtení člověka zastará, když se mu založí zakázka nebo na něj zakázka přejde: počet a seznam jeho zakázek už neplatí', function (Closure $change) {
    // Roli zákazníka má už předem, jinak by čtení zastaralo jejím přidáním.
    $person = People::create($this->company, 'Petr Svoboda', '777299004');
    $read = linkedPersonRead($this, $person);

    expect($change($this, $person))->toBeTrue()
        ->and($read)->toContain('"jobs_count":0')
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
})->with([
    'založená' => [fn (mixed $test, string $person): bool => Jobs::create($test->company, $person) !== ''],
    'převedená' => [fn (mixed $test, string $person): bool => linkedCustomerChange($test, $test->job, $person)],
]);

// Zakázku ze seznamu hlídá čtení samo; u zakázky mimo seznam zbývá jen ID předchozího zákazníka v události.
it('čtení předchozího zákazníka zastará i převedením zakázky, která se do seznamu nevešla', function () {
    $previous = Jobs::load($this->company, $this->job)->customer_person_id;
    $other = People::create($this->company, 'Petr Svoboda', '777299005');
    TimeTravel::to($this, '2026-11-23 10:01');
    foreach (range(1, PeopleRecordKind::JOBS) as $number) {
        Jobs::create($this->company, $previous, "Zakázka {$number}");
    }
    $read = linkedPersonRead($this, $previous);

    expect(linkedCustomerChange($this, $this->job, $other))->toBeTrue()
        ->and($read)->toContain('"jobs_count":'.(PeopleRecordKind::JOBS + 1))->not->toContain($this->job)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read);
});

it('čtení člověka nezastará zakázkou jiného zákazníka ani jejím převedením na někoho třetího', function () {
    $person = People::create($this->company, 'Petr Svoboda', '777299006');
    $third = People::create($this->company, 'Karel Dvořák', '777299007');
    $read = linkedPersonRead($this, $person);

    $job = Jobs::create($this->company, Jobs::load($this->company, $this->job)->customer_person_id);

    expect(linkedCustomerChange($this, $job, $third))->toBeTrue()
        ->and($read)->toContain($person)
        ->and(linkedRemembered($this, GetRecordTool::NAME))->toBe($read);
});
