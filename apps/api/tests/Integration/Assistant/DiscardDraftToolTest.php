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
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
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

/*
 * Zahození konceptu faktury nebo dobropisu (#1514, UC-10 story #51): `discard_draft` nad akcí `DeleteDocumentDraft`.
 * Verzi konceptu bere kód z konceptu, ne model; čekající karta k vystavení se stáhne dřív, než se koncept smaže.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „zahoď tu fakturu pro Nováka“: koncept s čekající kartou | koncept smazán i s položkami, karta stažená, krok v deníku (DirectWriteStepLogTest) |
 * | koncept dobropisu bez karty | smazán bez karty |
 * | koncept podle jména zákazníka | jeho jediný koncept |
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
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('koncept s čekající kartou k vystavení se smaže i s položkami a karta se stáhne', function () {
    Issuing::bankAccount($this->scene->company);
    $lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null]];
    $model = FakeModel::swap([
        Reply::withToolCall(ProposeInvoiceTool::NAME, ['job_id' => $this->job, 'name' => null, 'person_id' => null, 'lines' => $lines], id: 'call_invoice'),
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
