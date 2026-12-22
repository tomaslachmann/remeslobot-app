<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ProposeInvoice\ChangedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Documents\Drafts\Sources\DraftLineSources;
use App\Domain\Documents\Drafts\Sources\KeptSources;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Proposals\CardLines\Lines\EditedCardLines;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\People;
use Tests\Support\PriceList;

/*
 * Přeúčtování (#1464, story #65 UC-8): položky účtenky jdou do řádků konceptu faktury jedinou úpravou konceptu
 * (`ReviseInvoiceDraft`) se zdrojem — náklad a položka účtenky, odděleně od původu ceny. Zdroj se ověří (firma,
 * zakázka, nezrušený, jinde nepřeúčtovaný), u uložené položky ho drží server (úprava větou i na kartě) a vystavení
 * ho převezme až do pečeti; přeúčtovaný náklad nejde zrušit ani přeřadit k jiné zakázce.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $this->owner = Actor::tradesman($this->company->id, $user->id);
    $this->job = DocumentDrafts::job($this->company);
    $this->draft = DocumentDrafts::create($this->company, job: $this->job);
    [$this->cost, $this->receiptLines] = sourcesReceipt($this->company, $this->owner, $this->job);
});

/** Účtenka z fotky u zakázky `$job` se dvěma přečtenými položkami (#1463); vrátí `[cost_id, [line_id, line_id]]`. */
function sourcesReceipt(Company $company, Actor $owner, ?string $job, string $suffix = 'uctenka'): array
{
    $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'company', $company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $job, 'Hornbach Brno', '2026-11-20', 123450, 'CZK', null, []), actor: $owner)->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    $line = fn (int $position, string $name, int $price) => ['position' => $position, 'name' => $name, 'quantity' => '1', 'unit' => 'piece', 'unit_price' => $price, 'total' => $price, 'unclear' => []];
    $ids = CompanyActions::run($company, new RecordReceiptLines($cost, $photo, [$line(1, 'Lepidlo', 38990), $line(2, 'Spárovačka', 45470)]), actor: $owner)->data['line_ids'] ?? [];

    return [$cost, $ids];
}

/** Název a zdroj uložených položek konceptu testu. */
function draftSources(object $test): array
{
    return array_map(fn (DraftLine $line) => [$line->name, $line->sourceCostId, $line->sourceReceiptLineId], CompanyContext::run($test->company->id, fn () => DraftLines::of(Document::query()->findOrFail($test->draft))));
}

/** Položka konceptu z položky účtenky: prodejní cena je řečená, ne nákupní. */
function sourcedLine(?string $cost, ?string $receiptLine, string $name = 'Lepidlo', int $price = 45000): DraftLine
{
    return new DraftLine($name, '1', Unit::Piece, $price, null, 'said', null, false, $cost, $receiptLine);
}

it('přidání účtenky = položky konceptu + položky se zdrojem jednou úpravou; zdroj je vedle původu ceny', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line()]);
    $before = CompanyContext::run($this->company->id, fn () => DraftLines::of(Document::query()->findOrFail($this->draft)));

    $result = DraftRevisions::revise($this->company, $this->draft, 2, [...$before, sourcedLine($this->cost, $this->receiptLines[0]), sourcedLine($this->cost, $this->receiptLines[1], 'Spárovačka', 52000)]);

    $stored = CompanyContext::run($this->company->id, fn () => DB::table('document_lines')->where('document_id', $this->draft)->orderBy('position')->get(['origin', 'source_cost_id', 'source_receipt_line_id'])->map(fn ($row) => (array) $row)->all());
    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data['changes'])->toBe([['line' => 2, 'change' => 'added', 'fields' => []], ['line' => 3, 'change' => 'added', 'fields' => []]])
        ->and($stored)->toBe([
            ['origin' => 'said', 'source_cost_id' => null, 'source_receipt_line_id' => null],
            ['origin' => 'said', 'source_cost_id' => $this->cost, 'source_receipt_line_id' => $this->receiptLines[0]],
            ['origin' => 'said', 'source_cost_id' => $this->cost, 'source_receipt_line_id' => $this->receiptLines[1]],
        ]);
});

it('opakované přidání téže účtenky do téhož konceptu nic nezmění, změna zdroje je změna pole source', function () {
    $lines = [sourcedLine($this->cost, $this->receiptLines[0])];
    DraftRevisions::revise($this->company, $this->draft, 1, $lines);

    $again = DraftRevisions::revise($this->company, $this->draft, 2, $lines);
    $moved = DraftRevisions::revise($this->company, $this->draft, 3, [sourcedLine($this->cost, $this->receiptLines[1])]);

    expect($again->ok())->toBeTrue($again->reason ?? '')
        ->and($again->data['changes'])->toBe([])
        ->and($moved->data['changes'])->toBe([['line' => 1, 'change' => 'changed', 'fields' => [DraftLine::SOURCE]]])
        ->and(CompanyActions::events($this->company, 'document.draft_revised'))->toHaveCount(3);
});

it('neplatný zdroj úpravu odmítne s pořadím položky a nic nezapíše', function (Closure $source, string $code) {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line()]);
    [$cost, $receiptLine] = $source($this);

    $result = DraftRevisions::revise($this->company, $this->draft, 2, [DraftRevisions::line(), ...array_map(fn (?string $line) => sourcedLine($cost, $line), is_array($receiptLine) ? $receiptLine : [$receiptLine])]);

    expect($result->rejectionCode(''))->toBe($code)
        ->and($result->data['line'] ?? null)->toBe(is_array($receiptLine) ? 3 : 2)
        ->and(DocumentDrafts::load($this->company, $this->draft)->version)->toBe(2)
        ->and(DraftRevisions::stored($this->company, $this->draft))->toHaveCount(1);
})->with([
    'neexistující náklad' => [fn ($t) => [(string) Str::uuid7(), null], 'unknown_cost'],
    'náklad, který není UUID' => [fn ($t) => ['cost-1', null], 'invalid_line_source'],
    'položka účtenky bez nákladu' => [fn ($t) => [null, $t->receiptLines[0]], 'invalid_line_source'],
    'položka účtenky jiného nákladu' => [fn ($t) => [sourcesReceipt($t->company, $t->owner, $t->job, 'jina')[0], $t->receiptLines[0]], 'invalid_line_source'],
    'táž položka účtenky dvakrát' => [fn ($t) => [$t->cost, [$t->receiptLines[0], $t->receiptLines[0]]], 'invalid_line_source'],
    'náklad jiné zakázky' => [fn ($t) => [sourcesReceipt($t->company, $t->owner, DocumentDrafts::job($t->company), 'jinde')[0], null], 'cost_other_job'],
    'režie do faktury zakázky' => [fn ($t) => [sourcesReceipt($t->company, $t->owner, null, 'rezie')[0], null], 'cost_other_job'],
    'zrušený náklad' => [function ($t) {
        CompanyActions::run($t->company, new CancelCost($t->cost), actor: $t->owner);

        return [$t->cost, $t->receiptLines[0]];
    }, 'cost_cancelled'],
]);

it('náklad cizí firmy je neznámý náklad', function () {
    $other = Companies::create('Novák stavby');
    $user = Companies::user();
    Companies::addMember($other, $user);
    [$foreign] = sourcesReceipt($other, Actor::tradesman($other->id, $user->id), DocumentDrafts::job($other), 'cizi');

    expect(DraftRevisions::revise($this->company, $this->draft, 1, [sourcedLine($foreign, null)])->rejectionCode(''))->toBe('unknown_cost');
});

it('táž položka účtenky ani celý náklad jinde přeúčtovat nejde; výsledek řekne kde (po položkách, #1465)', function () {
    $other = DocumentDrafts::create($this->company, job: $this->job);
    DraftRevisions::revise($this->company, $other, 1, [sourcedLine($this->cost, $this->receiptLines[0])]);

    $inDraft = DraftRevisions::revise($this->company, $this->draft, 1, [sourcedLine($this->cost, $this->receiptLines[0])]);
    expect(Issuing::run($this->company, Issuing::action($this->company, $other))->ok())->toBeTrue();
    $issued = DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, null)]);
    $number = CompanyContext::run($this->company->id, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($other)));

    expect($inDraft->rejectionCode(''))->toBe('cost_already_billed')
        ->and($inDraft->reason)->toBe(sprintf(DraftLineSources::RECEIPT_LINE_BILLED, BilledCosts::IN_DRAFT))
        ->and($inDraft->data)->toMatchArray(['document_id' => $other, 'issued' => false, 'line' => 1])
        ->and($issued->rejectionCode(''))->toBe('cost_already_billed')
        ->and($issued->reason)->toBe(sprintf(DraftLineSources::COST_BILLED, sprintf(BilledCosts::ON_INVOICE, $number)))
        ->and($issued->data)->toMatchArray(['document_id' => $other, 'issued' => true, 'line' => 2]);
});

it('vystavení zdroj převezme a pečeť ho váže; položka bez zdroje má v pečeti tvar jako dřív', function () {
    $result = Issuing::issue($this->company, [DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0])], $this->draft);
    $sealed = CompanyContext::run($this->company->id, fn () => (new ReflectionMethod(Seal::class, 'lines'))->invoke(null, $this->draft));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->not->toBe(Document::DRAFT)
        ->and(array_keys($sealed[0]))->toBe(['position', 'name', 'quantity', 'unit', 'unit_price', 'currency', 'vat_code', 'vat_mode', 'vat_rate_bp', 'origin', 'price_list_item_id', 'corrected_line_id'])
        ->and(array_slice($sealed[1], -2))->toBe(['source_cost_id' => strtolower($this->cost), 'source_receipt_line_id' => strtolower($this->receiptLines[0])])
        ->and(CompanyContext::run($this->company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('přeúčtovaný náklad nejde zrušit; z konceptu odebraný zase jde', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [sourcedLine($this->cost, $this->receiptLines[0])]);
    $other = DocumentDrafts::create($this->company, job: $this->job);
    [$issuedCost, $issuedLines] = sourcesReceipt($this->company, $this->owner, $this->job, 'vystavena');
    expect(Issuing::issue($this->company, [sourcedLine($issuedCost, $issuedLines[0])], $other)->ok())->toBeTrue();

    $inDraft = CompanyActions::run($this->company, new CancelCost($this->cost), actor: $this->owner);
    $onIssued = CompanyActions::run($this->company, new CancelCost($issuedCost), actor: $this->owner);
    DraftRevisions::revise($this->company, $this->draft, 2, [DraftRevisions::line()]);
    $removed = CompanyActions::run($this->company, new CancelCost($this->cost), actor: $this->owner);

    expect($inDraft->rejectionCode(''))->toBe(CancelCost::BILLED)
        ->and($inDraft->data)->toMatchArray(['document_id' => $this->draft, 'issued' => false])
        ->and($onIssued->rejectionCode(''))->toBe(CancelCost::BILLED)
        ->and($onIssued->data)->toMatchArray(['document_id' => $other, 'issued' => true])
        ->and($removed->data['outcome'] ?? null)->toBe(CancelCost::CANCELLED)
        ->and(CompanyActions::events($this->company, 'cost.cancelled'))->toHaveCount(1);
});

it('úprava na kartě zdroj nesmaže: karta ho nenese a zůstane z položky konceptu', function () {
    $stored = [sourcedLine($this->cost, $this->receiptLines[0])];

    $edited = EditedCardLines::of($stored, [['name' => 'Lepidlo flex', 'quantity' => '2', 'unit' => 'piece', 'unit_price' => 47000, 'vat_code' => null]]);

    expect([$edited[0]->sourceCostId, $edited[0]->sourceReceiptLineId])->toBe([$this->cost, $this->receiptLines[0]])
        ->and($edited[0]->changedFields($stored[0]))->not->toContain(DraftLine::SOURCE);
});

it('úprava větou zdroj neopisuje: koncept ho Báře řekne lidsky a nová položka ze zdroje nese náklad z volání a položku účtenky podle čísla', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0])]);
    $facts = CompanyContext::run($this->company->id, fn () => InvoiceDraftFacts::of(Document::query()->findOrFail($this->draft)));
    $json = json_decode(substr($facts, strlen(InvoiceDraftFacts::PREFIX), strpos($facts, '}]}') + 3 - strlen(InvoiceDraftFacts::PREFIX)), true);
    PriceList::acceptSignatures();
    $item = PriceList::confirmedItem($this->company, 'Lepidlo flex', 45000, $this->owner);

    $said = CompanyContext::run($this->company->id, fn () => SaidInvoiceLines::from([
        ['name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 480, 'price_list_item_id' => null, 'vat_code' => null, 'cost_id' => $this->cost, 'receipt_item' => 1],
        ['name' => 'Lepidlo flex', 'quantity' => '1', 'unit' => null, 'unit_price' => null, 'price_list_item_id' => $item, 'vat_code' => null, 'cost_id' => "costs/{$this->cost}", 'receipt_item' => 2],
        ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 500, 'price_list_item_id' => null, 'vat_code' => null, 'cost_id' => null, 'receipt_item' => null],
    ]));

    expect($json['lines'][0])->not->toHaveKey('from')
        ->and($json['lines'][1]['from'] ?? null)->toBe('položka z účtenky Hornbach Brno')
        ->and($json['lines'][1])->not->toHaveKey('cost_id')
        ->and([$said[0]->sourceCostId, $said[0]->sourceReceiptLineId])->toBe([$this->cost, $this->receiptLines[0]])
        ->and([$said[1]->sourceCostId, $said[1]->sourceReceiptLineId, $said[1]->priceListItemId])->toBe([$this->cost, $this->receiptLines[1], $item])
        ->and([$said[2]->sourceCostId, $said[2]->sourceReceiptLineId])->toBe([null, null])
        ->and(array_keys(SaidInvoiceLines::schema(sourced: true)['properties']))->toContain('cost_id', 'receipt_item')
        ->and(array_keys(SaidInvoiceLines::schema(sourced: true)['properties']))->not->toContain('receipt_line_id')
        ->and(array_keys(SaidInvoiceLines::schema()['properties']))->not->toContain('cost_id');
});

it('zdroj uložené položky drží server: úprava bez zdroje ho nesmaže, zmizí jen s odebráním položky', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0]), sourcedLine($this->cost, $this->receiptLines[1], 'Spárovačka', 52000)]);
    $sources = fn () => array_map(fn (DraftLine $line) => [$line->name, $line->sourceCostId, $line->sourceReceiptLineId], CompanyContext::run($this->company->id, fn () => DraftLines::of(Document::query()->findOrFail($this->draft))));

    // „Pokládka je za 380 a lepidlo za 480“: model zdroj vynechá, položky jsou na svých místech.
    $edited = DraftRevisions::revise($this->company, $this->draft, 2, [DraftRevisions::line(unitPrice: 38000), sourcedLine(null, null, price: 48000), sourcedLine(null, null, 'Spárovačka', 52000)]);
    $afterEdit = $sources();
    // „Pokládku vyhoď“: položky se posunou, zdroj jde za stejným názvem a cenou; jiná položka na uvolněném místě ho nedostane.
    $shifted = DraftRevisions::revise($this->company, $this->draft, 3, [sourcedLine(null, null, 'Spárovačka', 52000), DraftRevisions::line(name: 'Lepidlo jiné', unitPrice: 48000)]);

    expect($edited->ok())->toBeTrue($edited->reason ?? '')
        ->and($edited->data['changes'])->toBe([['line' => 1, 'change' => 'changed', 'fields' => ['unit_price']], ['line' => 2, 'change' => 'changed', 'fields' => ['unit_price']]])
        ->and($afterEdit)->toBe([['Pokládka vinylu', null, null], ['Lepidlo', $this->cost, $this->receiptLines[0]], ['Spárovačka', $this->cost, $this->receiptLines[1]]])
        ->and($shifted->ok())->toBeTrue($shifted->reason ?? '')
        ->and($sources())->toBe([['Spárovačka', $this->cost, $this->receiptLines[1]], ['Lepidlo jiné', null, null]]);
});

it('posunutá položka se změněnou cenou zdroj drží: „pokládku vyhoď a lepidlo dej za 480“', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0])]);

    $result = DraftRevisions::revise($this->company, $this->draft, 2, [sourcedLine(null, null, price: 48000)]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(draftSources($this))->toBe([['Lepidlo', $this->cost, $this->receiptLines[0]]]);
});

it('zdroj nepřeskočí na jinou položku téhož názvu: „první dlažbu smaž“ nechá zdroj druhé', function () {
    [$second, $secondLines] = sourcesReceipt($this->company, $this->owner, $this->job, 'druha');
    $stored = [sourcedLine($this->cost, $this->receiptLines[0], 'Dlažba', 50000), sourcedLine($second, $secondLines[0], 'Dlažba', 30000)];
    DraftRevisions::revise($this->company, $this->draft, 1, $stored);

    $result = DraftRevisions::revise($this->company, $this->draft, 2, [sourcedLine(null, null, 'Dlažba', 30000)]);
    $said = CompanyContext::run($this->company->id, fn () => ReplacedLines::sentence($stored, [sourcedLine($second, $secondLines[0], 'Dlažba', 30000)]));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(draftSources($this))->toBe([['Dlažba', $second, $secondLines[0]]])
        ->and($said)->toBe(sprintf(ReplacedLines::RELEASED, 'Položka z účtenky Hornbach Brno', 'Dlažba'));
});

it('zdroj, který nejde přiřadit jednoznačně, se nepřilepí: zmizí a Bára se to dozví', function () {
    [$second, $secondLines] = sourcesReceipt($this->company, $this->owner, $this->job, 'druha');
    $stored = [DraftRevisions::line(name: 'Obklad'), DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0], 'Dlažba', 50000), sourcedLine($second, $secondLines[0], 'Dlažba', 30000)];
    $sent = [sourcedLine(null, null, 'Dlažba', 40000), sourcedLine(null, null, 'Dlažba', 45000)];

    $kept = KeptSources::onto($stored, $sent);
    $said = CompanyContext::run($this->company->id, fn () => ReplacedLines::sentence($stored, $kept));

    expect(array_map(fn (DraftLine $line) => $line->sourceCostId, $kept))->toBe([null, null])
        ->and($said)->toContain(sprintf(ReplacedLines::LOST, 'Dlažba', 'položka z účtenky Hornbach Brno'));
});

it('párování nezávisí na pořadí: dvojí běh = jeden běh a LOST sedí s databází po uložení', function () {
    [$second, $secondLines] = sourcesReceipt($this->company, $this->owner, $this->job, 'druha');
    $stored = [DraftRevisions::line(name: 'Obklad'), DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0], 'Dlažba', 50000), sourcedLine($second, $secondLines[0], 'Dlažba', 30000)];
    $sent = [new DraftLine('Dlažba', '2', Unit::Piece, 30000, null, 'said', null, false), sourcedLine(null, null, 'Dlažba', 99900)];
    DraftRevisions::revise($this->company, $this->draft, 1, $stored);

    $once = KeptSources::onto($stored, $sent);
    $said = CompanyContext::run($this->company->id, fn () => ReplacedLines::sentence($stored, $once));
    $result = DraftRevisions::revise($this->company, $this->draft, 2, $sent);
    $lostSaid = str_contains($said, sprintf(ReplacedLines::LOST, 'Dlažba', 'položka z účtenky Hornbach Brno'));
    $keptInDb = in_array($this->cost, array_column(draftSources($this), 1), true);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(KeptSources::onto($stored, $once))->toEqual($once)
        ->and(array_map(fn (DraftLine $line) => $line->sourceCostId, $once))->toBe([$second, $this->cost])
        ->and(draftSources($this))->toBe([['Dlažba', $second, $secondLines[0]], ['Dlažba', $this->cost, $this->receiptLines[0]]])
        ->and($lostSaid)->toBe(! $keptInDb);
});

it('zdroj se nepřilepí na dvojče bez zdroje: „vyhoď pokládku a druhé lepidlo, první dej za 480“', function () {
    $stored = [sourcedLine(null, null), DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0])];
    $sent = [sourcedLine(null, null, price: 48000)];
    DraftRevisions::revise($this->company, $this->draft, 1, $stored);

    $kept = KeptSources::onto($stored, $sent);
    $said = CompanyContext::run($this->company->id, fn () => ReplacedLines::sentence($stored, $kept));
    $result = DraftRevisions::revise($this->company, $this->draft, 2, $sent);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($kept[0]->sourceCostId)->toBeNull()
        ->and(draftSources($this))->toBe([['Lepidlo', null, null]])
        ->and($said)->toContain(sprintf(ReplacedLines::RELEASED, 'Položka z účtenky Hornbach Brno', 'Lepidlo'))
        ->and($said)->not->toContain('Lepidlo, 1 ks');
});

it('zdroj jen s nákladem se nezdvojí a druhý běh párování nic nezmění', function () {
    $stored = [sourcedLine($this->cost, null, 'Práce', 180000)];
    $sent = [sourcedLine(null, null, 'Práce', 180000), sourcedLine(null, null, 'Práce', 180000)];

    $once = KeptSources::onto($stored, $sent);
    $twice = KeptSources::onto($stored, $once);
    $copied = KeptSources::onto($stored, [sourcedLine($this->cost, null, 'Práce', 180000), sourcedLine(null, null, 'Práce', 180000)]);

    expect(array_map(fn (DraftLine $line) => $line->sourceCostId, $once))->toBe([$this->cost, null])
        ->and($twice)->toEqual($once)
        ->and(array_map(fn (DraftLine $line) => $line->sourceCostId, $copied))->toBe([$this->cost, null]);
});

it('náklad bez dokladu je ve výsledku „položka z nákladu“, ne z účtenky', function () {
    $spoken = CompanyActions::string(CompanyActions::run($this->company, new RecordCost(CostOrigin::Spoken, null, $this->job, null, null, 30000, 'CZK', null, [], 'Doprava materiálu'), actor: $this->owner)->data['cost_id'] ?? null, 'Náklad se nezapsal.');

    $from = CompanyContext::run($this->company->id, fn () => InvoiceDraftFacts::origins([DraftRevisions::line(), sourcedLine($spoken, null, 'Doprava'), sourcedLine($this->cost, null)]));

    expect($from)->toBe([1 => 'položka z nákladu Doprava materiálu', 2 => 'položka z účtenky Hornbach Brno']);
});

it('koncept bez zakázky přeúčtuje režijní náklad; náklad bez položky účtenky jde rozepsat do víc položek', function () {
    $draft = CompanyActions::string(CompanyActions::run($this->company, CreateDocumentDraft::forPerson(People::create($this->company, 'Eva Malá', '777100200'), InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept nevznikl.');
    [$overhead] = sourcesReceipt($this->company, $this->owner, null, 'rezie');

    $result = DraftRevisions::revise($this->company, $draft, 1, [sourcedLine($overhead, null), sourcedLine($overhead, null, 'Doprava materiálu', 30000)]);
    $other = DraftRevisions::revise($this->company, $draft, 2, [sourcedLine($this->cost, null)]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(array_map(fn (DraftLine $line) => $line->sourceCostId, CompanyContext::run($this->company->id, fn () => DraftLines::of(Document::query()->findOrFail($draft)))))->toBe([$overhead, $overhead])
        ->and($other->rejectionCode(''))->toBe('cost_other_job')
        ->and($other->reason)->toBe('Náklad, ze kterého položka je, není u téže zakázky jako faktura.');
});

it('přeúčtovaný náklad nejde přeřadit k jiné zakázce ani do režie; po odebrání z konceptu jde', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [sourcedLine($this->cost, $this->receiptLines[0])]);
    $other = DocumentDrafts::create($this->company, job: $this->job);
    [$issuedCost, $issuedLines] = sourcesReceipt($this->company, $this->owner, $this->job, 'vystavena');
    expect(Issuing::issue($this->company, [sourcedLine($issuedCost, $issuedLines[0])], $other)->ok())->toBeTrue();
    $version = fn (string $cost) => (int) CompanyContext::run($this->company->id, fn () => DB::table('costs')->where('id', $cost)->value('version'));
    $move = fn (string $cost, ?string $job) => CompanyActions::run($this->company, new CorrectCost($cost, $version($cost), jobId: $job, overhead: $job === null), actor: $this->owner);
    $elsewhere = DocumentDrafts::job($this->company);

    $inDraft = $move($this->cost, $elsewhere);
    $onIssued = $move($issuedCost, null);
    DraftRevisions::revise($this->company, $this->draft, 2, [DraftRevisions::line()]);
    $removed = $move($this->cost, $elsewhere);

    expect($inDraft->rejectionCode(''))->toBe(CancelCost::BILLED)
        ->and($inDraft->data)->toMatchArray(['document_id' => $this->draft, 'issued' => false])
        ->and($onIssued->rejectionCode(''))->toBe(CancelCost::BILLED)
        ->and($onIssued->data)->toMatchArray(['document_id' => $other, 'issued' => true])
        ->and($onIssued->reason)->not->toContain('dobropis')
        ->and($removed->ok())->toBeTrue($removed->reason ?? '')
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('costs')->where('id', $issuedCost)->value('job_id')))->toBe($this->job);
});

it('změnu zdroje řekne Báře lidsky, ne kódem pole', function () {
    $sentence = ChangedLines::sentence([['line' => 1, 'change' => 'changed', 'fields' => [DraftLine::SOURCE, 'unit_price']]], [sourcedLine($this->cost, null)]);

    expect($sentence)->toContain('(účtenka, ze které položka je, unit_price)')
        ->and($sentence)->not->toContain(DraftLine::SOURCE.',');
});
