<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DiscardDraft\DiscardDraftTool;
use App\Domain\Assistant\Tools\DiscardDraft\DraftTarget;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Zahození konceptu faktury nebo dobropisu (#1514, UC-10 story #51): `discard_draft` nad akcí `DeleteDocumentDraft`.
 * Verzi konceptu bere kód z konceptu, ne model; čekající karta k vystavení se stáhne dřív, než se koncept smaže.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „zahoď tu fakturu pro Nováka“: koncept s čekající kartou | koncept smazán i s položkami, karta stažená, krok v deníku (DirectWriteStepLogTest) |
 * | koncept dobropisu bez karty | smazán bez karty |
 * | koncept dobropisu s čekající kartou `issue_credit_note` | smazán, karta stažená |
 * | karta se stáhne jen u téhož `document_id` | karta jiného konceptu zůstane čekat |
 * | řemeslník kartu mezitím vyřídil | koncept zůstane, výsledek to říká (CARD_DECIDED) |
 * | karta zůstala čekat (rozhovor jiného člena), koncept je pryč; schválení | karta `failed`, nic se nevystaví, exekutor neskončí v `retrying` |
 * | smazání selže po stažení karty (souběžná úprava) | koncept zůstal, karta stažená, výsledek to říká (KEPT) |
 * | koncept podle jména zákazníka | jeho jediný koncept |
 * | koncept na zákazníka bez zakázky (`person_id`) | najde se; s konceptem jeho zakázky výčet obou (#1879) |
 * | doklad vystavený (podle ID i podle zakázky) | odmítnuto, Bára nabídne dobropis, doklad zůstane |
 * | dva koncepty zakázky | nic se nesmaže, výčet s ID; s document_id jde smazat ten vybraný |
 * | zakázka bez konceptu | není co zahodit |
 * | cizí firma / neznámé či špatné ID / bez cíle | nic se nezmění |
 * | koncept už smazaný | takový koncept tu není |
 * | obnovený tah po smazání | „už zahozený“, událost smazání jen jedna |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    $this->job = DocumentDrafts::job($company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání nebo z paměti nástrojů, test ten krok vynechává');
    $this->input = fn (array $input): array => ['document_id' => null, 'job_id' => null, 'name' => null, 'person_id' => null, ...$input];
    // Volání nástroje mimo tah; nový tah (klíč) pro každé volání, `$run` je obnovený tah.
    $this->turn = fn (): ToolRun => new ToolRun(
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now()),
        TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId),
    );
    $this->discard = function (array $input, ?ToolRun $run = null): ToolOutcome {
        $outcome = app(DiscardDraftTool::class)->run(new ToolCall('call_discard', DiscardDraftTool::NAME, (string) json_encode(($this->input)($input))), $run ?? ($this->turn)());
        Turns::drainEvents();

        return $outcome;
    };
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->pluck('id')->all());
    $this->events = fn (): array => array_column(CompanyActions::events($company, 'document.draft_deleted'), 'aggregate_id');
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->orderBy('created_at')->pluck('status')->all());
    $this->invoice = fn (): string => DocumentDrafts::create($company, job: $this->job);
    // Řemeslník řekne fakturu, Bára zavolá `propose_invoice`: vznikne koncept a čekající karta `issue_invoice`; vrátí ID konceptu.
    $this->proposeInvoice = function (string $job): string {
        $this->bank ??= Issuing::bankAccount($this->scene->company);
        $lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null]];
        FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null], id: 'call_invoice'), Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Fakturuj práci.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('documents')->where('job_id', $job)->where('state', Document::DRAFT)->orderByDesc('created_at')->value('id'));
    };
    // Co se děje s kartami jednoho konceptu: stavy karet `issue_invoice` a `issue_credit_note` podle `document_id`.
    $this->cardStates = fn (string $document): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereIn(DB::raw("payload->'command'->>'type'"), ['issue_invoice', 'issue_credit_note'])
        ->whereRaw("payload->'command'->'input'->>'document_id' = ?", [$document])->orderBy('created_at')->pluck('status')->all());
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('koncept s čekající kartou k vystavení se smaže i s položkami a karta se stáhne', function () {
    Issuing::bankAccount($this->scene->company);
    $lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null]];
    $model = FakeModel::swap([
        Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null], id: 'call_invoice'),
        Reply::withToolCall(DiscardDraftTool::NAME, ($this->input)(['job_id' => $this->job]), id: 'call_discard'),
        Reply::withText('Koncept jsem zahodila.'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj práci. A ne, zahoď ji.']);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    [, $discarded] = ReplyTurns::results($model);

    expect($discarded[1])->toBeFalse()
        ->and(explode("\n\nV tomto tahu", $discarded[0])[0])->toStartWith('Koncept je zahozený')
        ->toContain('"type":"invoice"', '"lines":1', DiscardDraftTool::WITHDRAWN)
        ->and(($this->drafts)())->toBe([])
        ->and(DocumentDrafts::count($this->scene->company, 'document_lines'))->toBe(0)
        ->and(($this->cards)())->toBe([ProposalStatus::Withdrawn->value]);
});

it('koncept dobropisu bez karty se smaže a faktura, kterou opravoval, zůstane', function () {
    $invoice = CreditNotes::invoice($this->scene->company);
    $credit = CreditNotes::draft($this->scene->company, $invoice);
    BlindFake::knows($credit, 'koncept z přípravy testu; Bára by ID dostala z výčtu konceptů');

    $outcome = ($this->discard)(['document_id' => $credit]);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Koncept je zahozený')->toContain('"type":"credit_note"')->not->toContain(DiscardDraftTool::WITHDRAWN)
        ->and(($this->events)())->toBe([$credit])
        ->and(DocumentDrafts::load($this->scene->company, $invoice)->state)->toBe(Document::ISSUED);
});

it('podle jména zákazníka se zahodí jeho jediný koncept', function () {
    $draft = ($this->invoice)();
    $person = Jobs::load($this->scene->company, $this->job)->customer_person_id;
    BlindFake::knows($person, 'zákazník zakázky z přípravy testu; Bára ho má z hledání');

    $outcome = ($this->discard)(['person_id' => $person]);

    expect($outcome->isError)->toBeFalse()
        ->and(($this->events)())->toBe([$draft]);
});

it('koncept na zákazníka bez zakázky se najde jeho person_id; s konceptem jeho zakázky jsou to dva a Bára dostane výčet (#1879)', function () {
    $company = $this->scene->company;
    $person = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($person, 'zákazník zakázky z přípravy testu; Bára ho má z hledání');
    $forPerson = fn (): string => CompanyActions::string(CompanyActions::run($company, CreateDocumentDraft::forPerson($person, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept na člověka nevznikl.');
    $alone = $forPerson();

    $first = ($this->discard)(['person_id' => $person]);
    $draft = ($this->invoice)();
    $own = $forPerson();
    $which = ($this->discard)(['person_id' => $person]);

    expect($first->isError)->toBeFalse()
        ->and(($this->events)())->toBe([$alone])
        ->and($which->text)->toStartWith('Nic se nezahodilo')->toContain($draft)->toContain($own)
        ->and(($this->drafts)())->toBe([$draft, $own]);
});

it('vystavený doklad se nezahodí, ať ho pošle ID nebo zakázka; Bára dostane dobropis', function () {
    $invoice = CreditNotes::invoice($this->scene->company);
    $job = DocumentDrafts::load($this->scene->company, $invoice)->job_id;
    BlindFake::knows($invoice, 'faktura z přípravy testu');
    BlindFake::knows($job, 'zakázka z přípravy testu');

    $byId = ($this->discard)(['document_id' => $invoice]);
    $byJob = ($this->discard)(['job_id' => $job]);

    expect([$byId->text, $byId->isError])->toBe([DraftTarget::ISSUED, true])
        ->and([$byJob->text, $byJob->isError])->toBe([DraftTarget::ISSUED, true])
        ->and(DraftTarget::ISSUED)->toContain(ProposeCreditNoteTool::NAME)
        ->and(DocumentDrafts::load($this->scene->company, $invoice)->state)->toBe(Document::ISSUED)
        ->and(($this->events)())->toBe([]);
});

it('dva koncepty zakázky: nic se nesmaže, Bára dostane výčet s ID; s document_id jde smazat vybraný', function () {
    $first = ($this->invoice)();
    $second = ($this->invoice)();
    DocumentDrafts::addLine($this->scene->company, $second);

    $which = ($this->discard)(['job_id' => $this->job]);

    expect($which->isError)->toBeFalse()
        ->and($which->text)->toStartWith('Nic se nezahodilo')->toContain($first, $second, '"lines":1')
        ->and(($this->drafts)())->toBe([$first, $second]);
    BlindFake::knows($second, 'ID konceptu z výčtu předchozího výsledku');

    $discarded = ($this->discard)(['document_id' => $second]);

    expect($discarded->isError)->toBeFalse()
        ->and(($this->drafts)())->toBe([$first])
        ->and(($this->events)())->toBe([$second]);
});

it('zakázka bez konceptu, neznámé a špatné ID, cizí firma a volání bez cíle nic nezmění', function () {
    $own = ($this->invoice)();
    $foreign = Companies::create('Cizí');
    $theirs = DocumentDrafts::create($foreign);
    $missing = (string) Str::uuid7();
    BlindFake::knows($theirs, 'koncept cizí firmy; Bára ho vidět nemá, test hlídá, že se k němu nedostane');
    BlindFake::knows($missing, 'neexistující ID z dřívějška');
    $other = DocumentDrafts::job($this->scene->company, '777000111');
    BlindFake::knows($other, 'zakázka z přípravy testu');

    $results = array_map(fn (array $input) => [($this->discard)($input)->text, true], [['job_id' => $other], ['document_id' => $theirs], ['document_id' => $missing], ['document_id' => 'koncept'], []]);

    expect(array_column($results, 0))->toBe([DraftTarget::NO_DRAFT, DraftTarget::NOT_FOUND, DraftTarget::NOT_FOUND, DraftTarget::NOT_FOUND, DraftTarget::NO_TARGET])
        ->and(($this->drafts)())->toBe([$own])
        ->and(DocumentDrafts::load($foreign, $theirs)->state)->toBe(Document::DRAFT);
});

it('koncept už smazaný: „takový koncept tu není“; obnovený tah řekne, že už je zahozený, a nesmaže nic znovu', function () {
    $draft = ($this->invoice)();
    $run = ($this->turn)();

    $first = ($this->discard)(['document_id' => $draft], $run);
    $restored = ($this->discard)(['document_id' => $draft], $run);
    $later = ($this->discard)(['document_id' => $draft]);

    expect($first->text)->toStartWith('Koncept je zahozený')
        ->and([$restored->text, $restored->isError])->toBe([DiscardDraftTool::ALREADY, false])
        ->and([$later->text, $later->isError])->toBe([DraftTarget::NOT_FOUND, true])
        ->and(($this->events)())->toBe([$draft]);
});

it('akce s neaktuální verzí konceptu se odmítne; verzi tedy bere kód z konceptu', function () {
    $draft = ($this->invoice)();

    $stale = CompanyActions::run($this->scene->company, new DeleteDocumentDraft($draft, 7));

    expect($stale->ok())->toBeFalse()
        ->and(($this->drafts)())->toBe([$draft])
        ->and(fn () => DocumentDrafts::load($this->scene->company, $draft))->not->toThrow(ModelNotFoundException::class);
});

it('nástroj je jen pro režim řemeslníka a nad akcí, která je volná za uživatele a zákazníkovi nikdy', function () {
    $tool = app(DiscardDraftTool::class);

    expect($tool->modes())->toBe([AssistantMode::Tradesman])
        ->and($tool->riskType())->toBe(DeleteDocumentDraft::class)
        ->and(class_implements(DeleteDocumentDraft::class))->toContain(FreeForUser::class, CustomerNever::class);
});

it('koncept dobropisu s čekající kartou issue_credit_note se smaže a karta se stáhne', function () {
    $invoice = CreditNotes::invoice($this->scene->company);
    $job = DocumentDrafts::load($this->scene->company, $invoice)->job_id;
    BlindFake::knows($job, 'zakázka z přípravy testu');
    FakeModel::swap([Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $job, 'document_number' => null, 'corrections' => [CreditNotes::quantity(2, '1')], 'reason' => CreditNotes::REASON], id: 'call_credit'), Reply::withText('Máš to na kartě.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Udělej dobropis.']);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    $credit = (string) CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('original_document_id', $invoice)->value('id'));
    BlindFake::knows($credit, 'koncept dobropisu z předchozího volání');

    expect(($this->cardStates)($credit))->toBe([ProposalStatus::Pending->value]);

    $outcome = ($this->discard)(['document_id' => $credit]);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Koncept je zahozený')->toContain('"type":"credit_note"', DiscardDraftTool::WITHDRAWN)
        ->and(($this->cardStates)($credit))->toBe([ProposalStatus::Withdrawn->value])
        ->and(($this->events)())->toBe([$credit])
        ->and(DocumentDrafts::load($this->scene->company, $invoice)->state)->toBe(Document::ISSUED);
});

it('stáhne se jen karta téhož konceptu; karta jiného konceptu zůstane čekat', function () {
    $first = ($this->proposeInvoice)($this->job);
    $other = DocumentDrafts::job($this->scene->company, '777000111');
    BlindFake::knows($other, 'jiná zakázka z přípravy testu');
    $second = ($this->proposeInvoice)($other);
    BlindFake::knows($first, 'koncept z předchozího volání');

    $outcome = ($this->discard)(['document_id' => $first]);

    expect($outcome->isError)->toBeFalse()
        ->and(($this->cardStates)($first))->toBe([ProposalStatus::Withdrawn->value])
        ->and(($this->cardStates)($second))->toBe([ProposalStatus::Pending->value])
        ->and(($this->drafts)())->toBe([$second]);
});

it('kartu řemeslník mezitím vyřídil: koncept zůstane a výsledek to říká', function () {
    $draft = ($this->proposeInvoice)($this->job);
    BlindFake::knows($draft, 'koncept z předchozího volání');
    // Karta se vyřídí ve chvíli, kdy ji nástroj načte jako čekající, ještě před stažením.
    Event::listen('eloquent.retrieved: '.Proposal::class, function (Proposal $card) {
        CompanyActions::run($this->scene->company, new RunStatement('update proposals set status = ?, answer = ?::jsonb, answered_at = now() where id = ?', [ProposalStatus::Answered->value, '{"decision":"approve"}', $card->id]));
    });

    $outcome = ($this->discard)(['document_id' => $draft]);
    Event::forget('eloquent.retrieved: '.Proposal::class);

    expect([$outcome->text, $outcome->isError])->toBe([DiscardDraftTool::CARD_DECIDED, true])
        ->and(($this->drafts)())->toBe([$draft])
        ->and(($this->cardStates)($draft))->toBe([ProposalStatus::Answered->value])
        ->and(($this->events)())->toBe([]);
});

it('smazání selže po stažení karty (souběžná úprava konceptu): koncept zůstal, karta je stažená a výsledek to říká', function () {
    $draft = ($this->proposeInvoice)($this->job);
    BlindFake::knows($draft, 'koncept z předchozího volání');
    // Souběžná úprava: hned po stažení karty se posune verze konceptu, takže akce smazání s načtenou verzí odmítne.
    $bumped = false;
    DB::listen(function (QueryExecuted $query) use ($draft, &$bumped) {
        if (! $bumped && str_starts_with($query->sql, 'update "proposals"') && in_array(ProposalStatus::Withdrawn->value, $query->bindings, true)) {
            $bumped = true;
            DB::afterCommit(fn () => CompanyActions::run($this->scene->company, new RunStatement('update documents set version = version + 1 where id = ?', [$draft])));
        }
    });

    $outcome = ($this->discard)(['document_id' => $draft]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith('Koncept zůstal, nezahodil se:')->toContain('propose_invoice')->not->toContain('Nic se nezměnilo')
        ->and(($this->drafts)())->toBe([$draft])
        ->and(($this->cardStates)($draft))->toBe([ProposalStatus::Withdrawn->value])
        ->and(($this->events)())->toBe([]);
});

// Karta v rozhovoru jiného člena se nestáhne, koncept smaže `discard_draft`; řemeslník pak kartu schválí.
$approveAfterDelete = function (string $draft, string $card): void {
    $version = DocumentDrafts::load($this->scene->company, $draft)->version;
    CompanyActions::run($this->scene->company, new DeleteDocumentDraft($draft, $version));
    $hash = Proposals::load($this->scene->company, $card)->payload_hash;
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature($hash, Issuing::SIGNED));
    Turns::drainEvents();
    app(EventConsumers::class)->run();
};

// Věta, se kterou karta skončila: krok deníku vyřízení (#1874, review #1875 L4).
$settledReason = fn (string $card): mixed => CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->value('result'))['reason'] ?? null;

it('schválení karty faktury po zahozeném konceptu skončí čistě: karta failed, nic se nevystaví, exekutor neopakuje', function () use ($approveAfterDelete, $settledReason) {
    $draft = ($this->proposeInvoice)($this->job);
    $card = (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('status', ProposalStatus::Pending->value)->value('id'));

    $approveAfterDelete->call($this, $draft, $card);

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settledReason->call($this, $card))->toBe('Koncept faktury neexistuje.')
        ->and(DocumentDrafts::count($this->scene->company, 'documents'))->toBe(0)
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('consumer', 'proposals.executor')->count())->toBe(0);
});

it('schválení karty dobropisu po zahozeném konceptu skončí čistě: karta failed, žádný dobropis, exekutor neopakuje', function () use ($approveAfterDelete, $settledReason) {
    $invoice = CreditNotes::invoice($this->scene->company);
    $job = DocumentDrafts::load($this->scene->company, $invoice)->job_id;
    BlindFake::knows($job, 'zakázka z přípravy testu');
    FakeModel::swap([Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $job, 'document_number' => null, 'corrections' => [CreditNotes::quantity(2, '1')], 'reason' => CreditNotes::REASON], id: 'call_credit'), Reply::withText('Máš to na kartě.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Udělej dobropis.']);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    $credit = (string) CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('original_document_id', $invoice)->value('id'));
    $card = (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('status', ProposalStatus::Pending->value)->value('id'));

    $approveAfterDelete->call($this, $credit, $card);

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settledReason->call($this, $card))->toBe('Koncept dobropisu neexistuje.')
        ->and(DocumentDrafts::count($this->scene->company, 'documents'))->toBe(1)
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('consumer', 'proposals.executor')->count())->toBe(0);
});
