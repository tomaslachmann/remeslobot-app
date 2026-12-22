<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\CostCorrection;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\UnbilledReceiptItems;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\Sources\DraftLineSources;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Zapomenutý materiál u faktury a volba „jen náklad“ (#1466, story #65 UC-9; zakladatel 23. 11. 2026: „Ano, otázkou
 * u faktury“). Výsledek `propose_invoice` nese fakt, které nákupy zakázky nejsou zdrojem žádné položky faktury a řemeslník
 * o nich nerozhodl; jestli a jak se zeptat, posoudí Bára (měří eval). Volbu zapíše `clarify_cost`, hlídá ji koncept.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | u zakázky je nerozhodnutá účtenka | fakt s adresou nákladu, částkou a položkami; do konceptu se nic nepřidá, karta vznikne |
 * | materiál už na faktuře je, ale bez zdroje (z dřívějšího volání) | fakt netvrdí, že na faktuře není; zdroj jde doplnit u téže položky a fakt zmizí |
 * | faktura z přijaté nabídky, u zakázky účtenka | fakt řekne, že materiál může být v ceně nabídky; nic se nepřidá |
 * | část účtenky na jiné vystavené faktuře | fakt jen o zbytku s částkou zbytku; po dobropisu celé položky zase o celé účtence, s „jen náklad“ mlčí |
 * | zbytek účtenky s cenami bez DPH, nebo s DPH | částka zbytku řekne základ, poznaný ze všech položek |
 * | zbývá jen položka s nejasnou cenou | fakt za „nejasnou částku“ |
 * | mnoho účtenek a položek, nebo velký koncept | výčet má strop a řekne počet zbytku; výsledek se vejde do paměti nástrojů i s `invoice_id` a verzí |
 * | nový koncept s mnoha položkami bez zdroje, výčet se nevejde | krátká věta s počtem účtenek a s týmž upozorněním; `invoice_id` a verze zůstanou |
 * | účtenka, jejíž položky nikdo nečetl | fakt s `file_id`, čím položky přečíst |
 * | „nech to jen jako náklad“ | volba uložená na nákladu, částka zůstane, další výsledek faktury o něm mlčí |
 * | řemeslník neodpoví | nic se neuloží, fakt platí dál |
 * | zrušený náklad, režie, jiná zakázka, náklad z věty bez dokladu, celý přeúčtovaný, zbývá jen sleva | nic |
 * | lepidlo na faktuře, zbytek „jen náklad“ | lepidlo zůstane, nová položka z účtenky se odmítne |
 * | „přece jen to přeúčtuj“ | volba se zruší a položka projde |
 * | „jen náklad“ u nákupu celého na faktuře | odmítnuto s důvodem; část na vystavené a část v konceptu řekne obojí |
 * | volba spolu s nejasným údajem | údaj se upřesní, volba se odmítne zvlášť |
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
    $this->owner = Actor::assistantFor($company->id, $this->scene->workerId);
    $this->act = fn ($action) => CompanyActions::run($company, $action, actor: $this->scene->tradesman());
    // Účtenka z fotky; položky `[název, cena]` jen když je někdo četl (cena `null` je nejasná).
    $this->receipt = function (string $supplier, ?string $job, array $items = [], int $total = 84460, array $unclear = [], ?int $vat = null) use ($company): string {
        $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($supplier)), 'company', $company->id, 'communication');
        $cost = CompanyActions::string(($this->act)(new RecordCost(CostOrigin::ReceiptPhoto, $photo, $job, $supplier, in_array('purchased_on', $unclear, true) ? null : '2026-11-20', $total, 'CZK', $vat, $unclear))->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
        if ($items !== []) {
            ($this->act)(new RecordReceiptLines($cost, $photo, array_map(fn (array $item, int $index) => ['position' => $index + 1, 'name' => $item[0], 'quantity' => '1', 'unit' => 'package', 'unit_price' => $item[1], 'total' => $item[1], 'unclear' => $item[1] === null ? ['unit_price', 'total'] : []], $items, array_keys($items))));
        }

        return $cost;
    };
    $this->cost = fn (string $id): Cost => CompanyContext::run($company->id, fn () => Cost::query()->findOrFail($id));
    $this->draft = Issuing::draft($company, [new DraftLine('Pokládka', '1', Unit::LumpSum, 650000, null, 'said')], DocumentDrafts::create($company, job: $this->job));
    $this->version = fn (): int => CompanyContext::run($company->id, fn () => Document::query()->findOrFail($this->draft)->version);
    $this->names = fn (): array => CompanyContext::run($company->id, fn () => array_map(fn (DraftLine $line) => $line->name, DraftLines::of(Document::query()->findOrFail($this->draft))));
    $this->line = fn (string $name, int $price, ?string $cost = null, ?int $item = null): array => ['name' => $name, 'quantity' => '1', 'unit' => $cost === null ? 'lump_sum' : 'package', 'unit_price' => $price, 'price_list_item_id' => null, 'vat_code' => null, ...($cost === null ? [] : ['cost_id' => "costs/{$cost}", 'receipt_item' => $item])];
    $this->input = fn (?array $lines): array => ['invoice_id' => $this->draft, 'version' => ($this->version)(), 'job_id' => null, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null];
    $this->call = function (string $tool, array $input): ToolOutcome {
        $outcome = RecordTools::call(RecordTools::run($this->scene, AssistantMode::Tradesman, $this->owner), $tool, $input);
        Turns::drainEvents();

        return $outcome;
    };
    $this->invoice = fn (?array $lines = null): ToolOutcome => ($this->call)(ProposeInvoiceTool::NAME, ($this->input)($lines));
    // Další faktura téže zakázky, když je první vystavená (čekající koncept zakázky se použije znovu).
    $this->next = fn (?array $lines = null): ToolOutcome => ($this->call)(ProposeInvoiceTool::NAME, [...($this->input)($lines ?? [($this->line)('Doprava', 300)]), 'invoice_id' => null, 'version' => null, 'job_id' => $this->job]);
    $this->issue = function () use ($company): void {
        $lines = CompanyContext::run($company->id, fn () => DraftLines::of(Document::query()->findOrFail($this->draft)));
        expect(Issuing::issue($company, $lines, $this->draft)->ok())->toBeTrue();
    };
    $this->clarifyInput = fn (string $cost, array $input): array => ['cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false, ...$input];
    $this->clarify = fn (string $cost, array $input): ToolOutcome => ($this->call)(ClarifyCostTool::NAME, ($this->clarifyInput)($cost, $input));
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('nerozhodnutá účtenka zakázky je fakt ve výsledku faktury a nic se nepřidá; bez odpovědi platí dál', function () {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990], ['Spárovačka', 45470]]);
    $fact = sprintf(UnbilledReceiptItems::UNDECIDED, "účtenka Hornbach Brno z 2026-11-20 za 844,60 Kč (costs/{$cost}): 1 Lepidlo, 2 Spárovačka");

    $first = ($this->invoice)();
    $later = ($this->invoice)([($this->line)('Pokládka', 6600)]);

    // Karta na odpověď nečeká (zakladatel 22. 12. 2026: „Karta vznikne i tak“).
    expect($first->isError)->toBeFalse($first->text)
        ->and([$first->proposalId, $later->proposalId])->each->toBeString()
        ->and($first->text)->toContain($fact)
        ->and($later->text)->toContain($fact)
        ->and($later->text)->not->toContain('nejsou vedené z žádného nákladu')
        ->and(($this->names)())->toBe(['Pokládka'])
        ->and(($this->cost)($cost)->cost_only)->toBeFalse();
});

it('účtenka, jejíž položky nikdo nečetl, je ve faktu s file_id, nejasná částka i den jsou řečené', function () {
    $read = ($this->receipt)('Baumax', $this->job, total: 120000);
    $undated = ($this->receipt)('Uni Hobby', $this->job, unclear: ['purchased_on']);

    expect(($this->invoice)()->text)
        ->toContain("účtenka Baumax z 2026-11-20 za 1 200 Kč (costs/{$read}): položky zatím nepřečtené, přečte je read_receipt s file_id ".($this->cost)($read)->file_id.' a mode lines')
        ->toContain("účtenka Uni Hobby z neznámého dne za 844,60 Kč (costs/{$undated})");
});

it('„materiál nech jen jako náklad“ v rozhovoru: volba na nákladu, částka zůstane a faktura o něm dál mlčí', function () {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990]], 38990);
    BlindFake::knows($this->draft, 'koncept z přípravy testu; Bára ho má ze čtení zakázky, test ten krok vynechává');
    $model = FakeModel::swap([
        Reply::withToolCall(ProposeInvoiceTool::NAME, ($this->input)([($this->line)('Pokládka', 6600)]), id: 'call_invoice'),
        Reply::withToolCall(ClarifyCostTool::NAME, ($this->clarifyInput)($cost, ['billing' => CostCorrection::COST_ONLY]), id: 'call_cost'),
        Reply::withText('Hotovo, lepidlo z Hornbachu nechávám jen v nákladech.'),
    ]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Pokládka bude za 6 600 a materiál z Hornbachu nech jen jako náklad.']);

    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    [$invoice, $kept] = ReplyTurns::results($model);
    $payload = array_column(CompanyActions::events($this->scene->company, 'cost.corrected'), 'payload');
    $read = CompanyContext::run($this->scene->company->id, fn () => app(RecordKinds::class)->readForModel("costs/{$cost}", $this->owner));

    expect($invoice[0])->toContain("costs/{$cost}")
        ->and($kept[1])->toBeFalse()
        ->and($kept[0])->toContain(CostCorrection::KEPT)
        ->and($kept[0])->not->toContain(CostCorrection::PARTLY_BILLED)
        ->and([($this->cost)($cost)->cost_only, ($this->cost)($cost)->total])->toBe([true, 38990])
        ->and([$payload[0]['fields'] ?? null, $payload[0]['cost_only'] ?? null])->toBe([['cost_only'], true])
        ->and($read['cost_only'] ?? null)->toBeTrue()
        ->and(($this->invoice)()->text)->not->toContain('řemeslník zatím neřekl');
});

it('co zapomenutý materiál není, výsledek faktury neříká', function (Closure $prepare) {
    $prepare->call($this);

    $outcome = ($this->invoice)();

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and($outcome->text)->not->toContain('řemeslník zatím neřekl');
})->with([
    'zrušený náklad' => [function () {
        ($this->act)(new CancelCost(($this->receipt)('Hornbach', $this->job)));
    }],
    'režie' => [function () {
        ($this->receipt)('Hornbach', null);
    }],
    'účtenka jiné zakázky' => [function () {
        ($this->receipt)('Hornbach', $this->scene->jobId);
    }],
    'náklad z věty bez dokladu' => [function () {
        ($this->act)(new RecordCost(CostOrigin::Spoken, null, $this->job, null, '2026-11-20', 200000, 'CZK', null, [], 'cesta k Novákovi'));
    }],
    'celý náklad v tomhle konceptu' => [function () {
        $cost = ($this->receipt)('Hornbach', $this->job);
        ($this->invoice)([($this->line)('Materiál', 900, $cost)]);
    }],
    'z účtenky zbývá jen sleva' => [function () {
        $cost = ($this->receipt)('Hornbach', $this->job, [['Lepidlo', 38990], ['Sleva', -1000]], 37990);
        ($this->invoice)([($this->line)('Lepidlo', 450, $cost, 1)]);
    }],
]);

it('lepidlo na faktuře a zbytek „jen náklad“: lepidlo zůstane, nová položka z účtenky až po zrušení volby', function () {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990], ['Spárovačka', 45470]]);
    $glue = ($this->line)('Lepidlo', 450, $cost, 1);
    ($this->invoice)([$glue]);

    $kept = ($this->clarify)($cost, ['billing' => CostCorrection::COST_ONLY]);
    $repriced = ($this->invoice)([[...$glue, 'unit_price' => 460]]);
    $refused = ($this->invoice)([$glue, ($this->line)('Spárovačka', 520, $cost, 2)]);
    $names = ($this->names)();
    $items = CompanyContext::run($this->scene->company->id, fn () => app(RecordKinds::class)->readForModel("costs/{$cost}", $this->owner))['receipt_items'];
    $reopened = ($this->clarify)($cost, ['billing' => CostCorrection::REBILL]);
    $added = ($this->invoice)([$glue, ($this->line)('Spárovačka', 520, $cost, 2)]);

    expect($kept->text)->toContain(CostCorrection::KEPT.CostCorrection::PARTLY_BILLED)
        ->and($repriced->isError)->toBeFalse($repriced->text)
        ->and($repriced->text)->not->toContain('řemeslník zatím neřekl')
        ->and($refused->isError)->toBeTrue()
        ->and($refused->text)->toContain('položka 2: '.DraftLineSources::COST_ONLY.ProposeInvoiceTool::REOPEN_COST)
        ->and([$items[0]['rebilled'] ?? null, $items[0]['cost_only'] ?? null, $items[1]['cost_only'] ?? null])->toBe(['v konceptu faktury', null, true])
        ->and($names)->toBe(['Lepidlo'])
        ->and($reopened->text)->toContain(CostCorrection::REOPENED)
        ->and($added->isError)->toBeFalse($added->text)
        ->and(($this->names)())->toBe(['Lepidlo', 'Spárovačka']);
});

it('„jen náklad“ u nákupu, který je celý na faktuře, se odmítne a nic se nezmění', function (bool $issued, string $reason) {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990]], 38990);
    ($this->invoice)([($this->line)('Lepidlo', 450, $cost, 1)]);
    if ($issued) {
        ($this->issue)();
    }

    $outcome = ($this->clarify)($cost, ['billing' => CostCorrection::COST_ONLY]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toBe(CostCorrection::NOT_CHANGED.$reason)
        ->and(($this->cost)($cost)->cost_only)->toBeFalse();
})->with([
    'v konceptu' => [false, 'Nákup je celý přeúčtovaný v konceptu faktury. Nejdřív ho z konceptu odeber, pak ho jde nechat jen jako náklad.'],
    'na vystavené' => [true, 'Nákup je celý přeúčtovaný na vystavené faktuře, nechat ho jen jako náklad nejde.'],
]);

it('účtenka s nejasným datem: samotná volba projde, spolu s datem se datum upřesní a volba se odmítne zvlášť', function () {
    $alone = ($this->receipt)('Hornbach', $this->job, unclear: ['purchased_on']);
    $together = ($this->receipt)('Baumax', $this->job, unclear: ['purchased_on']);

    $kept = ($this->clarify)($alone, ['billing' => CostCorrection::COST_ONLY]);
    $clarified = ($this->clarify)($together, ['purchased_on' => '2026-11-19', 'billing' => CostCorrection::COST_ONLY]);

    expect($kept->isError)->toBeFalse($kept->text)
        ->and([($this->cost)($alone)->cost_only, ($this->cost)($alone)->unclear_fields])->toBe([true, ['purchased_on']])
        ->and($clarified->text)->toContain(ClarifyCostTool::NO_BILLING)
        ->and([($this->cost)($together)->cost_only, ($this->cost)($together)->purchased_on])->toBe([false, '2026-11-19']);
});

it('stejná volba podruhé nic nezmění a volba jde zadat i dřív, než je u nákladu doklad', function () {
    $cost = CompanyActions::string(($this->act)(new RecordCost(CostOrigin::Spoken, null, $this->job, null, '2026-11-20', 200000, 'CZK', null, [], 'cesta k Novákovi'))->data['cost_id'] ?? null, 'Náklad se nezapsal.');

    $first = ($this->act)(new CorrectCost($cost, 1, costOnly: true));
    $second = ($this->act)(new CorrectCost($cost, 2, costOnly: true));

    expect([$first->data['unchanged'] ?? null, $second->data['unchanged'] ?? null])->toBe([false, true])
        ->and(($this->cost)($cost)->version)->toBe(2);
});

it('materiál zapsaný na faktuře bez zdroje: fakt netvrdí, že na faktuře není, a zdroj jde doplnit u téže položky', function () {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990]], 38990);
    $work = ($this->line)('Pokládka', 6500);
    $bare = ($this->invoice)([$work, [...($this->line)('Lepidlo', 450), 'unit' => 'package']]);

    $later = ($this->invoice)();
    $sourced = ($this->invoice)([$work, ($this->line)('Lepidlo', 450, $cost, 1)]);

    expect($bare->text)->toContain(sprintf(UnbilledReceiptItems::UNSOURCED, '„Lepidlo“'))
        ->and($later->text)->not->toContain('nejsou vedené z žádného nákladu')
        ->and($later->text)->toContain("(costs/{$cost}): 1 Lepidlo. Že materiál na faktuře není, to neznamená: mohl se zapsat jako položka bez účtenky, i na dřívější faktuře, nebo být v ceně přijaté nabídky.")
        ->and($sourced->isError)->toBeFalse($sourced->text)
        ->and($sourced->text)->not->toContain('řemeslník zatím neřekl')
        ->and(($this->names)())->toBe(['Pokládka', 'Lepidlo']);
});

it('faktura z přijaté nabídky: fakt řekne, že materiál může být v ceně nabídky, a nic se nepřidá', function () {
    $company = $this->scene->company;
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990]], 38990);
    $quote = CompanyActions::string(CompanyActions::run($company, new CreateQuote($this->job, new QuoteContent([new QuoteLine('Pokládka včetně materiálu', '1.000', Unit::LumpSum, 1200000, 'non_payer', null, 'said')], 'net', '2026-11-05', null)))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    Quotes::setState($company, $quote, Quote::ACCEPTED);

    $outcome = ($this->call)(ProposeInvoiceTool::NAME, [...($this->input)(null), 'invoice_id' => null, 'version' => null, 'quote_id' => $quote]);

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and($outcome->text)->toContain("(costs/{$cost}): 1 Lepidlo", 'nebo být v ceně přijaté nabídky')
        ->and(($this->names)())->toBe(['Pokládka včetně materiálu']);
});

it('lepidlo na vystavené faktuře: další faktura řekne jen zbytek; dobropis celé položky ji vrátí, s „jen náklad“ ne', function (bool $costOnly) {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990], ['Spárovačka', 45470]]);
    ($this->invoice)([($this->line)('Lepidlo', 450, $cost, 1), ($this->line)('Pokládka', 6500)]);
    ($this->issue)();

    $rest = ($this->next)();
    if ($costOnly) {
        expect(($this->clarify)($cost, ['billing' => CostCorrection::COST_ONLY])->isError)->toBeFalse();
    }
    $credited = CreditNotes::issue($this->scene->company, $this->draft, [CreditNotes::quantity(1, '1')], -45000);
    $after = ($this->next)();

    expect($credited->ok())->toBeTrue($credited->reason ?? '')
        ->and($rest->text)->toContain("účtenka Hornbach Brno z 2026-11-20, část už je přeúčtovaná, zbývá za 454,70 Kč (nákupní ceny účtenky: z účtenky nejde poznat, jestli s DPH, nebo bez) (costs/{$cost}): 2 Spárovačka.")
        ->and(str_contains($after->text, "účtenka Hornbach Brno z 2026-11-20 za 844,60 Kč (costs/{$cost}): 1 Lepidlo, 2 Spárovačka."))->toBe(! $costOnly)
        ->and(str_contains($after->text, 'řemeslník zatím neřekl'))->toBe(! $costOnly);
})->with(['nerozhodnuto' => [false], 'zbytek „jen náklad“' => [true]]);

it('částka zbytku účtenky řekne, jestli jsou nákupní ceny s DPH, nebo bez, podle všech položek', function (int $paid, int $vat, string $basis) {
    $cost = ($this->receipt)('Hornbach', $this->job, [['Lepidlo', 50000], ['Lišta', 50000]], $paid, vat: $vat);

    expect(($this->invoice)([($this->line)('Lepidlo', 650, $cost, 1)])->text)
        ->toContain("část už je přeúčtovaná, zbývá za 500 Kč (nákupní ceny účtenky: {$basis}) (costs/{$cost}): 2 Lišta.");
})->with(['ceny bez DPH' => [121000, 21000, 'bez DPH'], 'ceny s DPH' => [100000, 17355, 'včetně DPH']]);

it('zbývá jen položka s nejasnou cenou: ve faktu je, za nejasnou částku', function () {
    $cost = ($this->receipt)('Hornbach', $this->job, [['Lepidlo', 38990], ['Lišta', null]]);

    expect(($this->invoice)([($this->line)('Lepidlo', 450, $cost, 1)])->text)
        ->toContain("účtenka Hornbach z 2026-11-20, část už je přeúčtovaná, zbývá za nejasnou částku (costs/{$cost}): 2 Lišta.");
});

it('mnoho účtenek a položek: výčet má strop, řekne počet zbytku a výsledek se vejde do paměti nástrojů', function (int $draftLines, int $atLeast) {
    foreach (range(1, 12) as $n) {
        ($this->receipt)("Stavebniny {$n}", $this->job, array_map(fn (int $i) => ["Flexibilní lepidlo na velkoformátovou dlažbu, pytel číslo {$i}", 1000], range(1, 40)), 40000);
    }
    $draftLines === 0 || Issuing::draft($this->scene->company, array_map(fn (int $i) => new DraftLine(str_repeat('Pokládka dlažby v koupelně ', 5).$i, '1', Unit::LumpSum, 10000, null, 'said'), range(1, $draftLines)), $this->draft);

    $text = ($this->invoice)()->text;
    preg_match('/nevešly \(počet: (\d+)\)/u', $text, $omitted);
    $limit = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory()->resultChars;

    expect(mb_strlen($text))->toBeLessThanOrEqual($limit)
        ->and($text)->toContain('"invoice_id":"'.$this->draft.'","version":'.($this->version)())
        ->and(substr_count($text, 'účtenka Stavebniny') + (int) ($omitted[1] ?? 0))->toBe(12)
        ->and((int) ($omitted[1] ?? 0))->toBeGreaterThan($atLeast)
        ->and($draftLines > 0 || str_contains($text, 'další položky (počet: '))->toBeTrue();
})->with(['krátký koncept' => [0, 0], 'velký koncept: vejde se jich míň' => [38, 8]]);

it('nový koncept s mnoha položkami bez zdroje: místo výčtu krátká věta s počtem účtenek a výsledek se vejde do paměti nástrojů', function () {
    ($this->issue)();
    ($this->receipt)('Hornbach', $this->job, [['Lepidlo', 38990]], 38990);
    ($this->receipt)('Baumax', $this->job);

    $outcome = ($this->next)(array_map(fn (int $i) => ($this->line)(str_repeat('Pokládka dlažby v koupelně ', 5).$i, 100), range(1, 36)));
    $draft = CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('state', Document::DRAFT)->firstOrFail());

    expect($outcome->isError)->toBeFalse($outcome->text)
        ->and($outcome->text)->toContain(sprintf(UnbilledReceiptItems::TOO_LONG, 2), '"invoice_id":"'.$draft->id.'","version":'.$draft->version)
        ->and($outcome->text)->toContain('nebo být v ceně přijaté nabídky', 'řekni to řemeslníkovi a sama ho nepřidávej')
        ->and($outcome->text)->not->toContain('nejsou vedené z žádného nákladu')
        ->and(mb_strlen($outcome->text))->toBeLessThanOrEqual(app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory()->resultChars);
});

it('„jen náklad“, když je část na vystavené faktuře a zbytek v konceptu: důvod řekne obojí a po odebrání z konceptu projde', function () {
    $cost = ($this->receipt)('Hornbach Brno', $this->job, [['Lepidlo', 38990], ['Spárovačka', 45470]]);
    ($this->invoice)([($this->line)('Lepidlo', 450, $cost, 1)]);
    ($this->issue)();
    ($this->next)([($this->line)('Spárovačka', 520, $cost, 2)]);

    $refused = ($this->clarify)($cost, ['billing' => CostCorrection::COST_ONLY]);
    ($this->next)();
    $kept = ($this->clarify)($cost, ['billing' => CostCorrection::COST_ONLY]);

    expect($refused->text)->toBe(CostCorrection::NOT_CHANGED.'Nákup je celý přeúčtovaný, část na vystavené faktuře a část v konceptu faktury. Když jeho položky z konceptu odebereš, půjde tahle část nechat jen jako náklad.')
        ->and($kept->isError)->toBeFalse($kept->text)
        ->and(($this->cost)($cost)->cost_only)->toBeTrue();
});
