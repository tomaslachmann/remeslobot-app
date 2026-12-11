<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftTarget;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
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
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Úprava konceptu faktury větou (#1509, UC-3 story #51) přes šev tahu s fake modelem: výsledek `propose_invoice` nese
 * `invoice_id`, verzi a položky s čísly; úpravu („práce je za 15 000“) Bára pošle s nimi jako úplný seznam, kód zavolá
 * `ReviseInvoiceDraft` a nová karta nahradí starou. Že model z věty pozná řádek, nebo se zeptá, měří eval. Firma je
 * neplátce s účtem a údaji pro doklady, zákazník Jan Novák má jednu zakázku (Koupelna Nováková).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | faktura z věty | výsledek nese koncept: `invoice_id`, verzi a položky s čísly v tvaru vstupu `lines` |
 * | „práce je za 15 000“ s invoice_id a verzí | řádek změněn, verze +1, nová karta nahradí starou, Bára řekne novou částku a dostane novou verzi |
 * | faktura mezitím vystavená | odmítnuto, Bára nabídne dobropis; nic nového nevznikne |
 * | zastaralá verze (mezitím úprava mimo tah, třeba na kartě) | nic se nezmění; Bára dostane aktuální položky a verzi a zeptá se |
 * | úprava položek bez verze | nic se nezmění; Bára dostane aktuální položky a verzi |
 * | jen platební podmínky (lines null) se starou verzí | projde: verze hlídá jen položky |
 * | faktura bez zakázky upravená přes invoice_id | upraví se týž koncept na zákazníka, druhý nevznikne |
 * | neznámé nebo cizí invoice_id | nic se nezmění, Bára dostane, že fakturu nenajde |
 * | obnovený tah úpravy | tatáž karta a částka i s konceptem, druhá verze se nezapíše |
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
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $this->lines = [
        ['name' => 'Dlažba', 'quantity' => '12', 'unit' => 'square_metre', 'unit_price' => 140000, 'price_list_item_id' => null, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1800000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    $this->input = fn (array $input): array => ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba] bez dovětku tahu.
    $this->call = function (array $input): array {
        $model = FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, ($this->input)($input), id: 'call_revise'), Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj koupelnu.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        $result = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $result[0])[0], $result[1]];
    };
    // Koncept z věty a jeho ID, jak ho Bára má z výsledku (v dalším tahu z paměti nástrojů).
    $this->drafted = function (array $input = []): string {
        ($this->call)($input);
        $id = CompanyContext::run($this->scene->company->id, fn () => (string) Document::query()->where('state', Document::DRAFT)->latest('created_at')->value('id'));
        BlindFake::knows($id, 'koncept z prvního tahu; Bára má invoice_id z výsledku propose_invoice v paměti nástrojů');

        return $id;
    };
    // Věta s konceptem, jak ji nástroj řekne ve firmě tahu.
    $this->facts = fn (string $id): string => CompanyContext::run($company->id, fn () => InvoiceDraftFacts::of(Document::query()->findOrFail($id)));
    // Koncepty faktur firmy: komu patří, verze a ceny položek.
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Document $draft) => ['job' => $draft->job_id, 'version' => $draft->version, 'prices' => DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')->pluck('unit_price')->all()])->all());
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => [$card->status, json_decode($card->payload, true)['command']['input']['payable']])->all());
    $this->pending = fn (int $payable, string $more = ''): string => ProposeDecision::PENDING.' '.$more.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of($payable), sprintf(InvoiceCards::SENDS, 'SMS'));
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('výsledek faktury z věty nese koncept: invoice_id, verzi a položky s čísly v tvaru vstupu', function () {
    [$text, $error] = ($this->call)([]);
    $id = CompanyContext::run($this->scene->company->id, fn () => (string) Document::query()->value('id'));
    $facts = json_decode(Str::between($text, InvoiceDraftFacts::PREFIX, '. Úpravu'), true);

    expect($error)->toBeFalse()
        ->and($text)->toBe(($this->pending)(3480000)."\n\n".sprintf(InvoiceDraftFacts::DRAFT, json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
        ->and($facts)->toBe(['invoice_id' => $id, 'version' => 2, 'lines' => [
            ['line' => 1, 'name' => 'Dlažba', 'quantity' => '12.000', 'unit' => 'square_metre', 'unit_price' => 140000, 'price_list_item_id' => null, 'vat_code' => null, 'vat_estimated' => false],
            ['line' => 2, 'name' => 'Práce', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 1800000, 'price_list_item_id' => null, 'vat_code' => null, 'vat_estimated' => false],
        ]]);
});

it('úprava s invoice_id a verzí: řádek změněn, verze +1, nová karta nahradí starou a Bára dostane novou částku i verzi', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 1500000;

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect([$text, $error])->toBe([($this->pending)(3180000, CommandCards::REPLACED.' ')."\n\n".($this->facts)($id), false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1500000]]])
        ->and(($this->cards)())->toBe([['withdrawn', 3480000], ['pending', 3180000]]);
});

it('faktura mezitím vystavená: nic se nezmění a Bára nabídne dobropis', function () {
    $id = ($this->drafted)();
    $card = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('proposals')->value('id'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature(Proposals::load($this->scene->company, $card)->payload_hash, Issuing::SIGNED));
    Turns::drainEvents();
    $this->lines[1]['unit_price'] = 1500000;

    $result = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($result)->toBe([InvoiceDraftTarget::ISSUED, true])
        ->and(($this->drafts)())->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Document::query()->count()))->toBe(1);
});

it('zastaralá verze: nic se nezmění, Bára dostane aktuální položky a verzi a zeptá se', function () {
    $id = ($this->drafted)();
    // Úprava mimo tah (třeba na kartě, #1490) posune verzi.
    Issuing::draft($this->scene->company, [Issuing::freeRow(), Issuing::freeRow(150000)], $id);
    $this->lines[1]['unit_price'] = 1500000;

    $result = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($result)->toBe([($this->facts)($id)."\n\n".InvoiceDraftTarget::STALE, false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 150000]]])
        ->and(($this->cards)())->toBe([['pending', 3480000]]);
});

it('úprava položek bez verze: nic se nezmění a Bára dostane aktuální položky a verzi', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 1500000;

    $result = ($this->call)(['invoice_id' => $id, 'job_id' => null]);

    expect($result)->toBe([($this->facts)($id)."\n\n".InvoiceDraftTarget::VERSION_REQUIRED, false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 2, 'prices' => [140000, 1800000]]]);
});

it('jen platební podmínky se starou verzí projdou: verze hlídá jen položky', function () {
    $id = ($this->drafted)();
    Issuing::draft($this->scene->company, [Issuing::freeRow()], $id);

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 1, 'job_id' => null, 'lines' => null, 'due_days' => 30]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(($this->pending)(280000, CommandCards::REPLACED.' '))
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000]]]);
});

it('faktura bez zakázky upravená přes invoice_id: upraví se týž koncept na zákazníka', function () {
    $id = ($this->drafted)(['job_id' => null, 'name' => 'Jan Novák', 'without_job' => true]);
    $this->lines[1]['unit_price'] = 1500000;

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(($this->pending)(3180000, CommandCards::REPLACED.' ').InvoiceJob::KEEP_WITHOUT_JOB)
        ->and(($this->drafts)())->toBe([['job' => null, 'version' => 3, 'prices' => [140000, 1500000]]]);
});

it('neznámé nebo cizí invoice_id: nic se nezmění a Bára dostane, že fakturu nenajde', function (Closure $invoice) {
    $id = $invoice();
    BlindFake::knows($id, 'test chyby: id, které ve firmě není; nástroj ho má odmítnout');

    $result = ($this->call)(['invoice_id' => $id, 'version' => 1, 'job_id' => null]);

    expect($result)->toBe([InvoiceDraftTarget::NOT_FOUND, true])
        ->and(($this->drafts)())->toBe([]);
})->with([
    'neznámé' => [fn () => (string) Str::uuid7()],
    'cizí firma' => [function (): string {
        $other = Companies::create('Svoboda');

        return DocumentDrafts::create($other, job: Jobs::create($other, People::create($other, 'Petr Dvořák', '777000222')));
    }],
]);

it('obnovený tah úpravy řekne totéž a druhou verzi nezapíše', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 1500000;
    $company = $this->scene->company;
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId));
    $direct = function () use ($id, $run) {
        $outcome = app(ProposeInvoiceTool::class)->run(new ToolCall('call_restored', ProposeInvoiceTool::NAME, (string) json_encode(($this->input)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]))), $run);
        Turns::drainEvents();

        return $outcome;
    };

    $first = $direct();
    $again = $direct();

    // Obnovený tah větu o nahrazené kartě neopakuje (`CommandCards::raised`), zbytek je týž i s konceptem.
    expect([$again->text, $again->isError, $again->proposalId])->toBe([str_replace(CommandCards::REPLACED.' ', '', $first->text), false, $first->proposalId])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1500000]]])
        ->and(($this->cards)())->toBe([['withdrawn', 3480000], ['pending', 3180000]]);
});
