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
use App\Domain\Assistant\Tools\ProposeInvoice\ChangedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftTarget;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\TurnKey;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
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
use Tests\Support\Documents\DraftRevisions;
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
 * | „práce je za 15 000“ s invoice_id a verzí | řádek změněn, verze +1, nová karta nahradí starou, Bára řekne novou částku, dostane změněné položky a pole a novou verzi |
 * | opis výsledku beze změny (položka ceníku i volná) | verze se neposune, nic se nezapíše, věta o změnách není |
 * | plátce, sazba jen odhad, opis výsledku | sazba zůstane odhadem (výsledek ji nese jako null s vat_estimated), verze se neposune |
 * | invoice_id s job_id, jménem nebo person_id jiného zákazníka | nic se nezmění, Bára dostane, ať invoice_id pošle bez nich, nebo fakturu bez invoice_id |
 * | invoice_id s job_id téže zakázky | projde jako úprava |
 * | koncept se změnil mezi kontrolou verze a zápisem | nic se nezmění; Bára dostane aktuální položky a verzi jako u zastaralé verze |
 * | zákazník pro dohody a riziko u volání s invoice_id | zákazník dokladu (zakázky i faktury bez zakázky) |
 * | faktura mezitím vystavená | odmítnuto, Bára nabídne dobropis; nic nového nevznikne |
 * | zastaralá verze (mezitím úprava mimo tah, třeba na kartě) | nic se nezmění; Bára dostane aktuální položky a verzi a zeptá se |
 * | úprava položek bez verze | nic se nezmění; Bára dostane aktuální položky a verzi |
 * | jen platební podmínky (lines null) se starou verzí | projde: verze hlídá jen položky |
 * | faktura bez zakázky upravená přes invoice_id | upraví se týž koncept na zákazníka, druhý nevznikne |
 * | neznámé, cizí invoice_id nebo invoice_id dobropisu | nic se nezmění, Bára dostane, že fakturu nenajde |
 * | obnovený tah úpravy | tatáž karta a částka i s konceptem, druhá verze se nezapíše |
 * | obnovený tah po vystavení | výsledek koncept nenese |
 * | řádek konceptu na položku mezitím vyřazenou z ceníku (#524), opis nebo nová cena | řádek zůstane se svou cenou (i řečenou dřív) a sazbou; nová cena je řečená |
 * | nový odkaz na vyřazenou položku (i druhý řádek na tutéž) nebo jiná jednotka u jejího řádku | nic se nezmění; Bára dostane důvod |
 * | víc řádků konceptu na tutéž vyřazenou položku: jeden odebraný, jiné pořadí, přejmenovaný, jiné množství | každý drží cenu svého řádku bez ohledu na pořadí |
 * | totéž a nejde říct, který řádek to je, a cena řečená není | nic se nezmění; Bára se zeptá na cenu |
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
        ['name' => 'Dlažba', 'quantity' => '12', 'unit' => 'square_metre', 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 18000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    $this->input = fn (array $input): array => ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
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
    // Položky z výsledku, jak je Bára opíše zpátky do lines (bez čísla položky a příznaku odhadu, které vstup nemá).
    // Opis konceptu z výsledku: Bára přečte cenu „350 Kč“ a pošle 350. Číslo test bere z uložené položky, ne z textu.
    $this->opis = fn (string $id): array => array_map(
        fn (array $line, int $hellers) => [...Arr::except($line, ['line', 'vat_estimated']), 'unit_price' => $hellers / 100],
        json_decode(Str::between(($this->facts)($id), InvoiceDraftFacts::PREFIX, '. Úpravu'), true)['lines'],
        CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')->pluck('unit_price')->all()),
    );
    // Koncepty faktur firmy: komu patří, verze a ceny položek.
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Document $draft) => ['job' => $draft->job_id, 'version' => $draft->version, 'prices' => DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')->pluck('unit_price')->all()])->all());
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => [$card->status, json_decode($card->payload, true)['command']['input']['payable']])->all());
    // Přímé volání nástroje v jednom tahu (obnovený tah, souběh): týž běh a klíč při každém volání.
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $this->turn = $turn;
    $this->toolCall = fn (array $input): ToolCall => new ToolCall('call_direct', ProposeInvoiceTool::NAME, (string) json_encode(($this->input)($input)));
    $this->direct = function (array $input) use ($turn) {
        $outcome = app(ProposeInvoiceTool::class)->run(($this->toolCall)($input), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($turn->companyId, $this->scene->workerId)));
        Turns::drainEvents();

        return $outcome;
    };
    $this->pending = fn (int $payable, string $more = ''): string => ProposeDecision::PENDING.' '.$more.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of($payable), sprintf(InvoiceCards::SENDS, 'SMS'));
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('výsledek faktury z věty nese koncept: invoice_id, verzi a položky v tvaru vstupu s cenou k vyslovení', function () {
    [$text, $error] = ($this->call)([]);
    $id = CompanyContext::run($this->scene->company->id, fn () => (string) Document::query()->value('id'));
    $facts = json_decode(Str::between($text, InvoiceDraftFacts::PREFIX, '. Úpravu'), true);

    expect($error)->toBeFalse()
        ->and($text)->toBe(($this->pending)(3480000)."\n\n".sprintf(InvoiceDraftFacts::DRAFT, json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
        ->and($facts)->toBe(['invoice_id' => $id, 'version' => 2, 'lines' => [
            ['line' => 1, 'name' => 'Dlažba', 'quantity' => '12.000', 'unit' => 'square_metre', 'unit_price' => '1 400 Kč', 'price_list_item_id' => null, 'vat_code' => null, 'vat_estimated' => false],
            ['line' => 2, 'name' => 'Práce', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '18 000 Kč', 'price_list_item_id' => null, 'vat_code' => null, 'vat_estimated' => false],
        ]]);
});

it('úprava s invoice_id a verzí: řádek změněn, verze +1, nová karta nahradí starou a Bára dostane novou částku i verzi', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 15000;

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect([$text, $error])->toBe([($this->pending)(3180000, CommandCards::REPLACED.' ').sprintf(ChangedLines::SAID, '2 „Práce“ changed (unit_price)')."\n\n".($this->facts)($id), false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1500000]]])
        ->and(($this->cards)())->toBe([['withdrawn', 3480000], ['pending', 3180000]]);
});

it('faktura mezitím vystavená: nic se nezmění a Bára nabídne dobropis', function () {
    $id = ($this->drafted)();
    $card = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('proposals')->value('id'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature(Proposals::load($this->scene->company, $card)->payload_hash, Issuing::SIGNED));
    Turns::drainEvents();
    $this->lines[1]['unit_price'] = 15000;

    $result = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($result)->toBe([InvoiceDraftTarget::ISSUED, true])
        ->and(($this->drafts)())->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Document::query()->count()))->toBe(1);
});

it('zastaralá verze: nic se nezmění, Bára dostane aktuální položky a verzi a zeptá se', function () {
    $id = ($this->drafted)();
    // Úprava mimo tah (třeba na kartě, #1490) posune verzi.
    Issuing::draft($this->scene->company, [Issuing::freeRow(), Issuing::freeRow(150000)], $id);
    $this->lines[1]['unit_price'] = 15000;

    $result = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($result)->toBe([($this->facts)($id)."\n\n".InvoiceDraftTarget::STALE, false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 150000]]])
        ->and(($this->cards)())->toBe([['pending', 3480000]]);
});

it('úprava položek bez verze: nic se nezmění a Bára dostane aktuální položky a verzi', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 15000;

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
    $this->lines[1]['unit_price'] = 15000;

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(($this->pending)(3180000, CommandCards::REPLACED.' ').sprintf(ChangedLines::SAID, '2 „Práce“ changed (unit_price)')."\n\n".InvoiceDraftFacts::PREFIX)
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
    $this->lines[1]['unit_price'] = 15000;
    $input = ['invoice_id' => $id, 'version' => 2, 'job_id' => null];

    $first = ($this->direct)($input);
    $again = ($this->direct)($input);

    // Obnovený tah větu o nahrazené kartě ani o změnách při zápisu neopakuje (`CommandCards::raised`), zbytek je týž i s konceptem.
    expect([$again->text, $again->isError, $again->proposalId])->toBe([str_replace([CommandCards::REPLACED.' ', sprintf(ChangedLines::SAID, '2 „Práce“ changed (unit_price)')], '', $first->text), false, $first->proposalId])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1500000]]])
        ->and(($this->cards)())->toBe([['withdrawn', 3480000], ['pending', 3180000]]);
});

it('obnovený tah po vystavení: výsledek koncept nenese', function () {
    $input = ['job_id' => $this->job];
    $first = ($this->direct)($input);
    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $first->proposalId, ['decision' => 'approve'], new DeviceSignature(Proposals::load($this->scene->company, (string) $first->proposalId)->payload_hash, Issuing::SIGNED));
    Turns::drainEvents();

    $again = ($this->direct)($input);

    expect($first->text)->toContain(InvoiceDraftFacts::PREFIX)
        ->and($again->text)->not->toContain(InvoiceDraftFacts::PREFIX)
        ->and(($this->drafts)())->toBe([]);
});

it('opis výsledku beze změny (položka ceníku i volná): verze se neposune a nic se nezapíše', function () {
    $item = PriceList::confirmedItem($this->scene->company);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    $this->lines[0] = ['name' => 'Pokládka vinylu', 'quantity' => '12', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null];
    $id = ($this->drafted)();
    $this->lines = ($this->opis)($id);

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect([$text, $error])->toBe([($this->pending)(2220000)."\n\n".($this->facts)($id), false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 2, 'prices' => [35000, 1800000]]])
        ->and(($this->cards)())->toBe([['pending', 2220000]]);
});

it('řádek konceptu na vyřazenou položku ceníku drží při úpravě větou svou cenu i sazbu, nová cena je řečená (#524)', function () {
    $company = $this->scene->company;
    PriceList::vatPayer($company, true);
    $item = (string) PriceList::add($company, vatCode: 'standard')->data['item_id'];
    PriceList::confirm($company, $item);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    // Dva řádky na tutéž položku se stejným názvem: s cenou ceníku a s řečenou; rozliší je jen cena.
    $listed = ['name' => 'Pokládka vinylu', 'quantity' => '12', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null];
    $this->lines = [[...$listed, 'quantity' => '2', 'unit_price' => 300], $listed];
    $id = ($this->drafted)();
    expect(PriceList::retire($company, $item)->ok())->toBeTrue();
    $stored = fn (): array => CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')
        ->get(['quantity', 'unit', 'unit_price', 'vat_code', 'origin', 'price_list_item_id'])->map(fn (object $row) => array_values((array) $row))->all());
    $line = fn (string $quantity, int $price, string $origin): array => [$quantity, 'square_metre', $price, 'standard', $origin, $item];
    expect($stored())->toBe([$line('2.000', 30000, 'said'), $line('12.000', 35000, 'price_list')]);

    // Řádky v opačném pořadí, ID velkými písmeny, bez sazby; k tomu nová volná položka.
    $sent = [...$listed, 'price_list_item_id' => strtoupper($item)];
    $this->lines = [
        [...$sent, 'quantity' => '13', 'unit' => 'square_metre', 'unit_price' => 350],
        [...$sent, 'quantity' => '3', 'unit_price' => 300],
        ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 500, 'price_list_item_id' => null, 'vat_code' => 'standard'],
    ];
    [, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and(array_slice($stored(), 0, 2))->toBe([$line('13.000', 35000, 'price_list'), $line('3.000', 30000, 'said')]);

    // Bez řečené ceny rozhodne stejné množství a cena zůstane; nová řečená cena se zapíše jako řečená.
    $this->lines = [[...$sent, 'quantity' => '13'], [...$sent, 'quantity' => '3', 'unit_price' => 320]];
    [, $error] = ($this->call)(['invoice_id' => $id, 'version' => 3, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and($stored())->toBe([$line('13.000', 35000, 'price_list'), $line('3.000', 32000, 'said')]);
});

it('nový odkaz na vyřazenou položku a jiná jednotka u jejího řádku neprojdou (#524)', function (Closure $lines, int $position, string $said) {
    $company = $this->scene->company;
    $item = PriceList::confirmedItem($company);
    $other = PriceList::confirmedItem($company, 'Lišty', 9000);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    BlindFake::knows($other, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    $listed = ['name' => 'Pokládka vinylu', 'quantity' => '12', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null];
    $this->lines = [$listed];
    $id = ($this->drafted)();
    expect(PriceList::retire($company, $item)->ok())->toBeTrue()
        ->and(PriceList::retire($company, $other)->ok())->toBeTrue();
    $this->lines = $lines($listed, $other);

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($error)->toBeTrue()
        ->and($text)->toContain("Položka {$position}: {$said}")
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 2, 'prices' => [35000]]]);
})->with([
    'jiná vyřazená položka místo té v konceptu' => [fn (array $line, string $other) => [[...$line, 'price_list_item_id' => $other]], 1, 'v ceníku firmy ji nenajdu'],
    'druhý řádek na tutéž' => [fn (array $line) => [$line, $line], 2, 'v ceníku firmy ji nenajdu'],
    'jiná jednotka' => [fn (array $line) => [[...$line, 'unit' => 'metre']], 1, 'položka ceníku je v jednotce'],
]);

it('víc řádků konceptu na tutéž vyřazenou položku se páruje celé najednou (#524)', function (array $names, array $sent, array $expected) {
    $company = $this->scene->company;
    PriceList::vatPayer($company, true);
    $item = (string) PriceList::add($company, vatCode: 'standard')->data['item_id'];
    PriceList::confirm($company, $item);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    $listed = ['unit' => null, 'price_list_item_id' => $item, 'vat_code' => null];
    // První řádek s řečenou cenou 300 Kč, druhý s cenou ceníku 350 Kč.
    $this->lines = [[...$listed, 'name' => $names[0], 'quantity' => '2', 'unit_price' => 300], [...$listed, 'name' => $names[1], 'quantity' => $names[2] ?? '12', 'unit_price' => null]];
    $id = ($this->drafted)();
    expect(PriceList::retire($company, $item)->ok())->toBeTrue();
    $this->lines = array_map(fn (array $line) => [...$listed, 'name' => $line[0], 'quantity' => $line[1], 'unit_price' => $line[2] ?? null, 'unit_price_with_vat' => $line[3] ?? false], $sent);

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    $stored = CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')->get(['unit_price', 'origin'])->map(fn (object $row) => array_values((array) $row))->all());
    if ($expected === []) {
        expect($error)->toBeTrue()
            ->and($text)->toContain('chybí cena.')
            ->and($stored)->toBe([[30000, 'said'], [35000, 'price_list']]);
    } else {
        expect($error)->toBeFalse()->and($stored)->toBe($expected);
    }
})->with([
    'první řádek odebraný' => [['X', 'X'], [['X', '12']], [[35000, 'price_list']]],
    'opačné pořadí' => [['X', 'X'], [['X', '12'], ['X', '2', 300]], [[35000, 'price_list'], [30000, 'said']]],
    'přejmenovaný řádek poslaný první' => [['A', 'B'], [['Z', '12'], ['A', '2']], [[35000, 'price_list'], [30000, 'said']]],
    'stejné množství, rozliší název' => [['A', 'B', '2'], [['B', '7']], [[35000, 'price_list']]],
    'cena s DPH se před párováním přepočte' => [['X', 'X'], [['X', '30'], ['X', '20', 363, true]], [[35000, 'price_list'], [30000, 'said']]],
    'nejde říct, který řádek' => [['X', 'X'], [['X', '20']], []],
    'dva řádky bez opory, jeden s cenou poslaný první' => [['X', 'X'], [['Y', '7', 400], ['Z', '8']], []],
]);

it('řádek konceptu na vyřazenou položku neztratí příznak odhadnuté sazby (#524)', function () {
    $company = $this->scene->company;
    PriceList::vatPayer($company, true);
    $item = (string) PriceList::add($company, vatCode: 'standard')->data['item_id'];
    PriceList::confirm($company, $item);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára ji má z hledání');
    $this->lines = [['name' => 'Pokládka vinylu', 'quantity' => '12', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null]];
    $id = ($this->drafted)();
    $old = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($id)))[0];
    $estimated = new DraftLine($old->name, $old->quantity, $old->unit, $old->unitPrice, $old->vatCode, $old->origin, $old->priceListItemId, vatEstimated: true);
    expect(DraftRevisions::revise($company, $id, 2, [$estimated])->ok())->toBeTrue()
        ->and(PriceList::retire($company, $item)->ok())->toBeTrue();
    $this->lines = [[...$this->lines[0], 'quantity' => '13']];

    [, $error] = ($this->call)(['invoice_id' => $id, 'version' => 3, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and(CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->pluck('vat_estimated')->all()))->toBe([true]);
});

it('opis bez zdroje u přeúčtované položky: zdroj drží server, verze se neposune a nic se nezapíše (#1464)', function () {
    $id = ($this->drafted)();
    $company = $this->scene->company;
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::Spoken, null, $this->job, null, null, 900000, 'CZK', null, [], 'Dlažba z Hornbachu'), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    $stored = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($id)));
    expect(DraftRevisions::revise($company, $id, 2, [$stored[0]->withSourceOf(new DraftLine('-', '1', Unit::Piece, 1, null, 'said', sourceCostId: $cost)), $stored[1]])->ok())->toBeTrue();
    $this->lines = array_map(fn (array $line) => Arr::except($line, ['from']), ($this->opis)($id));
    $revised = count(CompanyActions::events($company, 'document.draft_revised'));

    [$text, $error] = ($this->call)(['invoice_id' => $id, 'version' => 3, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and($text)->toContain('"from":"položka z nákladu Dlažba z Hornbachu"')
        ->and($text)->not->toContain(trim(explode('%s', ChangedLines::SAID)[0]))
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1800000]]])
        ->and(CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')->pluck('source_cost_id')->all()))->toBe([$cost, null])
        ->and(CompanyActions::events($company, 'document.draft_revised'))->toHaveCount($revised);
});

it('plátce se sazbou jen odhadem: opis výsledku sazbu nepotvrdí a verzi neposune', function () {
    PriceList::vatPayer($this->scene->company, true);
    $id = ($this->drafted)();
    $this->lines = ($this->opis)($id);
    $estimated = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')->pluck('vat_estimated')->all());

    [, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect($error)->toBeFalse()
        ->and(array_column($this->lines, 'vat_code'))->toBe([null, null])
        ->and($estimated())->toBe([true, true])
        ->and(array_column(($this->drafts)(), 'version'))->toBe([2]);
});

it('invoice_id s job_id, jménem nebo person_id jiného zákazníka: nic se nezmění', function (string $field) {
    $id = ($this->drafted)();
    $company = $this->scene->company;
    $other = People::create($company, 'Petr Dvořák', '777000222');
    $given = ['job_id' => Jobs::create($company, $other), 'name' => 'Petr Dvořák', 'person_id' => $other][$field];
    BlindFake::knows($given, 'test chyby: zakázka nebo zákazník jiné faktury');
    $this->lines[1]['unit_price'] = 15000;

    $result = ($this->call)(['invoice_id' => $id, 'version' => 2, 'job_id' => null, $field => $given]);

    expect($result)->toBe([InvoiceDraftTarget::MISMATCH, true])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 2, 'prices' => [140000, 1800000]]])
        ->and(($this->cards)())->toBe([['pending', 3480000]]);
})->with(['job_id', 'name', 'person_id']);

it('invoice_id s job_id téže zakázky projde jako úprava', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 15000;

    [, $error] = ($this->call)(['invoice_id' => $id, 'version' => 2]);

    expect($error)->toBeFalse()
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1500000]]]);
});

it('invoice_id dobropisu: nic se nezmění a Bára dostane, že fakturu nenajde', function () {
    $company = $this->scene->company;
    $issued = DocumentDrafts::create($company, job: $this->job);
    Issuing::issue($company, [Issuing::freeRow()], $issued);
    $credit = DocumentDrafts::create($company, CreditNoteType::NAME, $this->job, $issued);
    BlindFake::knows($credit, 'test chyby: dobropis místo faktury');

    $result = ($this->call)(['invoice_id' => $credit, 'version' => 1, 'job_id' => null]);

    expect($result)->toBe([InvoiceDraftTarget::NOT_FOUND, true])
        ->and(DocumentDrafts::load($company, $credit)->version)->toBe(1);
});

it('koncept se změnil mezi kontrolou verze a zápisem: nic se nezmění a Bára dostane aktuální koncept', function () {
    $id = ($this->drafted)();
    $this->lines[1]['unit_price'] = 15000;
    // Úprava jinde proběhne hned po tom, co nástroj koncept načetl a verzi zkontroloval.
    $once = true;
    Document::retrieved(function (Document $document) use ($id, &$once) {
        if ($once && $document->id === $id) {
            $once = false;
            DB::connection(Connections::OWNER)->table('documents')->where('id', $id)->increment('version');
        }
    });

    $outcome = ($this->direct)(['invoice_id' => $id, 'version' => 2, 'job_id' => null]);

    expect([$outcome->text, $outcome->isError])->toBe([($this->facts)($id)."\n\n".InvoiceDraftTarget::STALE, false])
        ->and(($this->drafts)())->toBe([['job' => $this->job, 'version' => 3, 'prices' => [140000, 1800000]]])
        ->and(($this->cards)())->toBe([['pending', 3480000]]);
});

it('zákazník pro dohody a riziko u volání s invoice_id je zákazník dokladu', function () {
    $tool = app(ProposeInvoiceTool::class);
    $novak = Jobs::load($this->scene->company, $this->job)->customer_person_id;
    $onJob = ($this->drafted)();
    $eva = People::create($this->scene->company, 'Eva Malá', '777000111');
    $onPerson = ($this->drafted)(['job_id' => null, 'name' => 'Eva Malá']);

    expect($tool->person(($this->toolCall)(['invoice_id' => $onJob, 'job_id' => null]), $this->turn))->toBe($novak)
        ->and($tool->person(($this->toolCall)(['invoice_id' => $onPerson, 'job_id' => null]), $this->turn))->toBe($eva);
});
