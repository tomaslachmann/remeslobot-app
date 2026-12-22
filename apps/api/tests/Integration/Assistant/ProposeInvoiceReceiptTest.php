<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\PurchasePricedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\UnbilledReceiptItems;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Lines\ReceiptLinesVat;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\Sources\DraftLineSources;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\TurnKey;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\PriceList;

/*
 * Bára přidá účtenku do konceptu faktury v rozhovoru (#1465, story #65 UC-8) přes šev tahu se slepým fakem: model
 * smí poslat jen ID, které viděl v promptu. Koncept založený mimo rozhovor vidí ve čtení zakázky, položky účtenky ve
 * čtení nákladu s číslem a nákupní cenou; do faktury je vybere číslem a server dosadí zdroj. Prodejní cenu řekl
 * řemeslník (nebo je z ceníku), nákupní cena je jen podklad. Že model cenu z ceníku vezme, nebo se zeptá, měří eval.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „přidej do faktury materiál z Hornbachu, lepidlo za 450 a spárovačku za 520“ | čtení zakázky ukáže koncept, čtení nákladu položky; koncept má obě položky se zdrojem, nic nezmizelo |
 * | táž položka účtenky na další faktuře téže zakázky | nic se nezapíše; Bára dostane, že je přeúčtovaná na faktuře s číslem |
 * | jiná položka téže účtenky na další faktuře | zapíše se se zdrojem |
 * | přeúčtovaná položka přejmenovaná a posunutá naráz („místo lepidla flexibilní a dej ho nahoru“) | Bára dostane zvlášť, že položka z účtenky na faktuře už není |
 * | po doptání na cenu nová položka z ceníku bez zdroje, u zakázky volné položky účtenky (živá zkouška 33) | Bára dostane nové položky bez nákladu a volné položky účtenek s adresou nákladu; se zdrojem, nebo když volné nejsou, nic |
 * | položka z účtenky za nákupní cenu, plátce s cenami bez DPH (živá zkouška 33, „za nákupku“) | Bára dostane, že se k nákupní ceně přičte DPH, a otázku s DPH, nebo bez; s jinou cenou nebo u nákupních cen bez DPH nic |
 * | „ta nákupka je s DPH“ (`unit_price_with_vat`, zakladatel 21. 12.: „Spočítá kód“) | cenu bez DPH spočítá kód výpočtem dokladu; 290 Kč při 21 % je základ 239,67 Kč a koncept 290,00 Kč |
 * | cena bez DPH, neplátce, ceny firmy s DPH | cena beze změny |
 * | cena s DPH a sazbu nikdo neřekl (jen odhad) | nic se nezapíše, Bára se zeptá na sazbu |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png('hornbach')), 'company', $company->id, 'communication');
    $this->cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $this->job, 'Hornbach Brno', '2026-11-20', 84460, 'CZK', null, []), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    $line = fn (int $position, string $name, int $price) => ['position' => $position, 'name' => $name, 'quantity' => '1', 'unit' => 'package', 'unit_price' => $price, 'total' => $price, 'unclear' => []];
    $this->receiptLines = CompanyActions::run($company, new RecordReceiptLines($this->cost, $photo, [$line(1, 'Lepidlo', 38990), $line(2, 'Spárovačka', 45470)]), actor: $this->scene->tradesman())->data['line_ids'] ?? [];
    // Koncept založený mimo rozhovor (karta, dřívější den): Bára o něm z paměti nástrojů neví.
    $this->draft = Issuing::draft($company, [new DraftLine('Pokládka', '1', Unit::LumpSum, 650000, null, 'said')], DocumentDrafts::create($company, job: $this->job));
    $this->sources = fn (string $draft): array => CompanyContext::run($company->id, fn () => array_map(fn (DraftLine $line) => [$line->name, $line->unitPrice, $line->sourceCostId, $line->sourceReceiptLineId], DraftLines::of(Document::query()->findOrFail($draft))));
    $this->input = fn (array $input): array => ['invoice_id' => null, 'version' => null, 'job_id' => null, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => [], 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
    $this->line = fn (string $name, int $price, ?int $item = null, string $unit = 'package'): array => ['name' => $name, 'quantity' => '1', 'unit' => $unit, 'unit_price' => $price, 'price_list_item_id' => null, 'vat_code' => null, ...($item === null ? [] : ['cost_id' => $this->cost, 'receipt_item' => $item])];
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $this->direct = function (array $input, int $call = 0) use ($turn) {
        $toolCall = new ToolCall("call_{$call}", ProposeInvoiceTool::NAME, (string) json_encode(($this->input)($input)));
        $outcome = app(ProposeInvoiceTool::class)->run($toolCall, new ToolRun($turn, TurnKey::call($turn->id, 1, $call), Actor::assistantFor($turn->companyId, $this->scene->workerId)));
        Turns::drainEvents();

        return $outcome;
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('„přidej do faktury materiál z Hornbachu“: koncept zakázky ve čtení zakázky, položky účtenky číslem, zdroj dosadí server', function () {
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    BlindFake::knows($this->cost, 'náklad z přípravy testu; Bára ho má z hledání nákladů, test ten krok vynechává');
    $model = FakeModel::swap([
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "jobs/{$this->job}"], id: 'call_job'),
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "costs/{$this->cost}"], id: 'call_cost'),
        Reply::withToolCall(ProposeInvoiceTool::NAME, ($this->input)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [
            ($this->line)('Pokládka', 6500, unit: 'lump_sum'), ($this->line)('Lepidlo', 450, 1), ($this->line)('Spárovačka', 520, 2),
        ]]), id: 'call_invoice'),
        Reply::withText('Přidala jsem lepidlo a spárovačku z Hornbachu, máš to na kartě.'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Přidej do faktury pro Nováka materiál z Hornbachu, lepidlo za 450 a spárovačku za 520.']);

    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    [$job, $cost, $invoice] = ReplyTurns::results($model);
    $receiptLine = fn (int $index) => strtolower($this->receiptLines[$index]);

    expect($job[0])->toContain('"invoice_draft":{"invoice_id":"'.$this->draft.'","version":2')
        ->and($cost[0])->toContain('"receipt_items":[{"item":1,"name":"Lepidlo"')
        ->and($cost[0])->toContain('"purchase_unit_price":"389,90 Kč"')
        ->and($cost[0])->not->toContain($this->receiptLines[0])
        ->and($invoice[1])->toBeFalse()
        ->and($invoice[0])->not->toContain('zmizely')
        ->and($invoice[0])->toContain('"from":"položka z účtenky Hornbach Brno"')
        ->and(($this->sources)($this->draft))->toBe([
            ['Pokládka', 650000, null, null],
            ['Lepidlo', 45000, strtolower($this->cost), $receiptLine(0)],
            ['Spárovačka', 52000, strtolower($this->cost), $receiptLine(1)],
        ]);
});

it('po položkách: táž položka na další faktuře téže zakázky se odmítne s číslem faktury, jiná položka projde', function () {
    $company = $this->scene->company;
    expect(Issuing::issue($company, [new DraftLine('Lepidlo', '1', Unit::Package, 45000, null, 'said', null, false, $this->cost, $this->receiptLines[0])], $this->draft)->ok())->toBeTrue();
    $number = CompanyContext::run($company->id, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($this->draft)));

    $same = ($this->direct)(['job_id' => $this->job, 'lines' => [($this->line)('Lepidlo', 450, 1)]]);
    $other = ($this->direct)(['job_id' => $this->job, 'lines' => [($this->line)('Spárovačka', 520, 2)]], 1);
    $second = CompanyContext::run($company->id, fn () => (string) Document::query()->where('state', Document::DRAFT)->value('id'));

    expect($same->text)->toContain(sprintf(DraftLineSources::RECEIPT_LINE_BILLED, "na faktuře {$number}"))
        ->and($other->isError)->toBeFalse()
        ->and(($this->sources)($second))->toBe([['Spárovačka', 52000, strtolower($this->cost), strtolower($this->receiptLines[1])]]);
});

it('cena položky z účtenky: z ceníku, jinak dotaz; nákupní cenu kód nedosadí', function () {
    $item = (string) PriceList::add($this->scene->company, 'Lepidlo', 'package', 45000)->data['item_id'];
    PriceList::confirm($this->scene->company, $item);
    $unpriced = fn (string $name, int $receiptItem, ?string $listed = null) => [...($this->line)($name, 0, $receiptItem), 'unit_price' => null, 'price_list_item_id' => $listed];

    $asked = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Pokládka', 6500, unit: 'lump_sum'), $unpriced('Lepidlo', 1, $item), $unpriced('Spárovačka', 2)]]);
    $untouched = ($this->sources)($this->draft);
    $listed = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Pokládka', 6500, unit: 'lump_sum'), $unpriced('Lepidlo', 1, $item)]], 1);

    expect($asked->isError)->toBeTrue()
        ->and($asked->text)->toContain('Položka 3: chybí cena. Zeptej se řemeslníka')
        ->and($untouched)->toBe([['Pokládka', 650000, null, null]])
        ->and($listed->isError)->toBeFalse()
        ->and(($this->sources)($this->draft))->toBe([['Pokládka', 650000, null, null], ['Lepidlo', 45000, strtolower($this->cost), strtolower($this->receiptLines[0])]]);
});

it('přeúčtovaná položka přejmenovaná a posunutá naráz: Bára dostane zvlášť, že položka z účtenky na faktuře už není', function () {
    $first = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Pokládka', 6500, unit: 'lump_sum'), ($this->line)('Lepidlo', 450, 1)]]);

    $renamed = ($this->direct)(['invoice_id' => $this->draft, 'version' => 3, 'lines' => [($this->line)('Flexibilní lepidlo', 450), ($this->line)('Pokládka', 6500, unit: 'lump_sum')]], 1);

    expect($first->isError)->toBeFalse()
        ->and($renamed->text)->toContain(sprintf(ReplacedLines::RELEASED, 'Položka z účtenky Hornbach Brno', 'Lepidlo'))
        ->and($renamed->text)->not->toContain('zmizely: Lepidlo')
        ->and(($this->sources)($this->draft))->toBe([['Flexibilní lepidlo', 45000, null, null], ['Pokládka', 650000, null, null]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => InvoiceDraftFacts::of(Document::query()->findOrFail($this->draft))))->not->toContain('"from"');
});

it('čtení zakázky nese čekající koncept faktury jen vlastníkovi: Hlídač bez uživatele ho nedostane', function () {
    $read = fn (Actor $actor) => CompanyContext::run($this->scene->company->id, fn () => app(RecordKinds::class)->readForModel("jobs/{$this->job}", $actor));

    expect($read($this->scene->tradesman())['invoice_draft'] ?? null)->toBe(CompanyContext::run($this->scene->company->id, fn () => InvoiceDraftFacts::data(Document::query()->findOrFail($this->draft))))
        ->and($read(Actor::assistant($this->scene->company->id)))->not->toHaveKey('invoice_draft');
});

it('po doptání na cenu nová položka z ceníku bez zdroje: Bára dostane volné položky účtenky zakázky; se zdrojem nic', function () {
    $item = (string) PriceList::add($this->scene->company, 'Lepidlo na dlažbu', 'package', 52000)->data['item_id'];
    PriceList::confirm($this->scene->company, $item);
    $listed = fn (array $source = []) => ['name' => 'Lepidlo na dlažbu', 'quantity' => '1', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => "price_list/{$item}", 'vat_code' => null, ...$source];
    $kept = ($this->line)('Pokládka', 6500, unit: 'lump_sum');
    $whole = "účtenka Hornbach Brno z 2026-11-20 za 844,60 Kč (costs/{$this->cost}): 1 Lepidlo, 2 Spárovačka";
    $rest = "účtenka Hornbach Brno z 2026-11-20, část už je přeúčtovaná, zbývá za 454,70 Kč (nákupní ceny účtenky: z účtenky nejde poznat, jestli s DPH, nebo bez) (costs/{$this->cost}): 2 Spárovačka";

    $bare = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [$kept, $listed()]]);
    $sourced = ($this->direct)(['invoice_id' => $this->draft, 'version' => 3, 'lines' => [$kept, $listed(['cost_id' => "costs/{$this->cost}", 'receipt_item' => 1])]], 1);
    $other = ($this->direct)(['invoice_id' => $this->draft, 'version' => 4, 'lines' => [$kept, $listed(), ($this->line)('Doprava', 300, unit: 'lump_sum')]], 2);

    expect($bare->isError)->toBeFalse()
        ->and($bare->text)->toContain(sprintf(UnbilledReceiptItems::UNSOURCED, '„Lepidlo na dlažbu“'), sprintf(UnbilledReceiptItems::UNDECIDED, $whole))
        ->and($sourced->text)->not->toContain('nejsou vedené z žádného nákladu')
        ->and(($this->sources)($this->draft)[1])->toBe(['Lepidlo na dlažbu', 52000, strtolower($this->cost), strtolower($this->receiptLines[0])])
        ->and($other->text)->toContain(sprintf(UnbilledReceiptItems::UNSOURCED, '„Doprava“'), sprintf(UnbilledReceiptItems::UNDECIDED, $rest));
});

it('nová položka bez zdroje, když položky účtenky zakázky jsou všechny přeúčtované: nic', function () {
    $all = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Lepidlo', 450, 1), ($this->line)('Spárovačka', 520, 2), ($this->line)('Doprava', 300, unit: 'lump_sum')]]);

    expect($all->isError)->toBeFalse()
        ->and($all->text)->not->toContain('nejsou vedené z žádného nákladu');
});

it('„za nákupku“: položka z účtenky za nákupní cenu u plátce s cenami bez DPH řekne, že se DPH přičte', function (?int $vat, int $total, int $price, bool $said) {
    PriceList::vatPayer($this->scene->company, true);
    $photo = app(Files::class)->storeTrusted(Actor::system($this->scene->company->id), FileFixtures::stream(FileFixtures::png('nakupka'.$vat.$total)), 'company', $this->scene->company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($this->scene->company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $this->job, 'Hornbach Brno', '2026-11-21', $total, 'CZK', $vat, []), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    CompanyActions::run($this->scene->company, new RecordReceiptLines($cost, $photo, [['position' => 1, 'name' => 'Spárovací hmota', 'quantity' => '1', 'unit' => 'package', 'unit_price' => 29000, 'total' => 29000, 'unclear' => []]]), actor: $this->scene->tradesman());
    $line = ['name' => 'Spárovací hmota', 'quantity' => '1', 'unit' => 'package', 'unit_price' => $price, 'price_list_item_id' => null, 'vat_code' => 'standard', 'cost_id' => "costs/{$cost}", 'receipt_item' => 1];

    $outcome = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Pokládka', 6500, unit: 'lump_sum'), $line]]);
    $vatSaid = $vat === null ? ReceiptLinesVat::UNKNOWN : ReceiptLinesVat::WITH_VAT;

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and(str_contains($outcome->text, sprintf(PurchasePricedLines::SAID, 'Spárovací hmota', 'Hornbach Brno', $vatSaid, '290 Kč')))->toBe($said)
        ->and(str_contains($outcome->text, 'DPH se k ní ještě přičte'))->toBe($said);
})->with([
    'DPH účtenky neznámá (live33)' => [null, 29000, 290, true],
    'nákupní ceny s DPH' => [5033, 29000, 290, true],
    'nákupní ceny bez DPH' => [6090, 35090, 290, false],
    'jiná cena než nákupní' => [null, 29000, 350, false],
]);

it('„za nákupku“ u neplátce DPH, nebo u cen s DPH, nic nepřičte, proto nic neříká', function (bool $payer, string $basis) {
    PriceList::vatPayer($this->scene->company, $payer);
    CompanyActions::run($this->scene->company, new RunStatement('update companies set price_basis = ? where id = ?', [$basis, $this->scene->company->id]));

    $outcome = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [($this->line)('Pokládka', 6500, unit: 'lump_sum'), [...($this->line)('Lepidlo', 0, 1), 'unit_price' => 389.9, 'vat_code' => 'standard']]]);

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and($outcome->text)->not->toContain('DPH se k ní ještě přičte');
})->with([
    'neplátce' => [false, 'net'],
    'plátce s cenami s DPH' => [true, 'gross'],
]);

it('„nákupka je s DPH“: základ spočítá kód výpočtem dokladu a koncept sedí s účtenkou na haléř', function (string $rate, float $said, int $base, int $total) {
    PriceList::vatPayer($this->scene->company, true);
    $line = [...($this->line)('Spárovací hmota', 0, 2), 'unit_price' => $said, 'vat_code' => $rate, 'unit_price_with_vat' => true];

    $outcome = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [$line]]);
    $totals = CompanyContext::run($this->scene->company->id, fn () => DraftLines::priced(DraftLines::of(Document::query()->findOrFail($this->draft)), CompanyPrices::current([]), CompanyPrices::current([])->taxableDate, PaymentMethod::Cashless)->totals);

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and(($this->sources)($this->draft))->toBe([['Spárovací hmota', $base, strtolower($this->cost), strtolower($this->receiptLines[1])]])
        ->and([$totals->base, $totals->total])->toBe([$base, $total])
        ->and($outcome->text)->toContain('"unit_price":"'.SpokenAmount::of($base).'"')
        ->and($outcome->text)->not->toContain('DPH se k ní ještě přičte');
})->with([
    '290 Kč při 21 %, DPH dolů (live33)' => ['standard', 290, 23967, 29000],
    '450 Kč při 21 %, DPH nahoru' => ['standard', 450, 37190, 45000],
    '290 Kč při 12 %, DPH dolů' => ['reduced', 290, 25893, 29000],
    '249 Kč při 12 %, DPH nahoru' => ['reduced', 249, 22232, 24900],
    // Ceny bez DPH s DPH nad součtem 100,00 Kč při 21 % nedají: 82,64 Kč je 99,99 Kč, 82,65 Kč je 100,01 Kč.
    '100 Kč při 21 %: cenami bez DPH nejde, o haléř méně' => ['standard', 100, 8264, 9999],
]);

it('cena bez DPH, neplátce a ceny firmy s DPH: údaj „s DPH“ cenu nemění', function (bool $payer, string $basis, bool $withVat, ?string $rate) {
    PriceList::vatPayer($this->scene->company, $payer);
    CompanyActions::run($this->scene->company, new RunStatement('update companies set price_basis = ? where id = ?', [$basis, $this->scene->company->id]));

    $outcome = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [[...($this->line)('Spárovací hmota', 290, 2), 'vat_code' => $rate, 'unit_price_with_vat' => $withVat]]]);

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and(($this->sources)($this->draft))->toBe([['Spárovací hmota', 29000, strtolower($this->cost), strtolower($this->receiptLines[1])]]);
})->with([
    'plátce, cena bez DPH' => [true, 'net', false, 'standard'],
    'neplátce, cena s DPH' => [false, 'net', true, null],
    'plátce s cenami s DPH' => [true, 'gross', true, null],
    'plátce s cenami s DPH a sazbou' => [true, 'gross', true, 'standard'],
]);

it('cena s DPH a sazbu nikdo neřekl: nic se nezapíše a Bára se zeptá na sazbu; s ní fakt o nákupce navede na údaj', function () {
    PriceList::vatPayer($this->scene->company, true);
    $photo = app(Files::class)->storeTrusted(Actor::system($this->scene->company->id), FileFixtures::stream(FileFixtures::png('nakupka-s-dph')), 'company', $this->scene->company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($this->scene->company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $this->job, 'Hornbach Brno', '2026-11-21', 29000, 'CZK', null, []), actor: $this->scene->tradesman())->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    CompanyActions::run($this->scene->company, new RecordReceiptLines($cost, $photo, [['position' => 1, 'name' => 'Spárovací hmota', 'quantity' => '1', 'unit' => 'package', 'unit_price' => 29000, 'total' => 29000, 'unclear' => []]]), actor: $this->scene->tradesman());
    $line = fn (?string $rate, bool $withVat) => ['name' => 'Spárovací hmota', 'quantity' => '1', 'unit' => 'package', 'unit_price' => 290, 'price_list_item_id' => null, 'vat_code' => $rate, 'cost_id' => "costs/{$cost}", 'receipt_item' => 1, 'unit_price_with_vat' => $withVat];

    $estimated = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [$line(null, true)]]);
    $untouched = ($this->sources)($this->draft);
    $asked = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [$line('standard', false)]], 1);
    $said = ($this->direct)(['invoice_id' => $this->draft, 'version' => 3, 'lines' => [$line('standard', true)]], 2);

    expect($estimated->isError)->toBeTrue()
        ->and($estimated->text)->toContain('Položka 1: cenu s DPH přepočítá nástroj na cenu bez DPH až podle sazby')
        ->and($untouched)->toBe([['Pokládka', 650000, null, null]])
        ->and($asked->text)->toContain('Když s DPH, pošli propose_invoice znovu s invoice_id, version a u té položky s unit_price_with_vat true; cenu bez DPH spočítá nástroj.')
        ->and($said->isError)->toBeFalse($said->text)
        ->and(($this->sources)($this->draft)[0][1])->toBe(23967)
        ->and($said->text)->not->toContain('DPH se k ní ještě přičte');
});

it('položka z ceníku s řečenou cenou s DPH: kód ji převede a cena ceníku bez DPH zůstane cenou ceníku', function () {
    PriceList::vatPayer($this->scene->company, true);
    $item = (string) PriceList::add($this->scene->company, 'Spárovací hmota', 'package', 23967, 'standard')->data['item_id'];
    PriceList::confirm($this->scene->company, $item);
    $listed = ['name' => 'Spárovací hmota', 'quantity' => '1', 'unit' => null, 'unit_price' => 290, 'price_list_item_id' => "price_list/{$item}", 'vat_code' => null, 'cost_id' => $this->cost, 'receipt_item' => 2, 'unit_price_with_vat' => true];

    $outcome = ($this->direct)(['invoice_id' => $this->draft, 'version' => 2, 'lines' => [$listed]]);
    $stored = CompanyContext::run($this->scene->company->id, fn () => DraftLines::of(Document::query()->findOrFail($this->draft))[0]);

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and([$stored->unitPrice, $stored->origin, $stored->vatCode])->toBe([23967, 'price_list', 'standard']);
});
