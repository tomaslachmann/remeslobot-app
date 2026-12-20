<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Seal\Seal;
use App\Domain\Documents\Seal\SealChain;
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

/*
 * Přeúčtování (#1464, story #65 UC-8): položky účtenky jdou do řádků konceptu faktury jedinou úpravou konceptu
 * (`ReviseInvoiceDraft`) se zdrojem — náklad a položka účtenky, odděleně od původu ceny. Zdroj se ověří (firma,
 * zakázka, nezrušený, jinde nepřeúčtovaný), projde úpravou větou i na kartě a vystavením až do pečeti; přeúčtovaný
 * náklad nejde zrušit.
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

it('náklad v jiném konceptu ani na vystaveném dokladu znovu přeúčtovat nejde', function () {
    $other = DocumentDrafts::create($this->company, job: $this->job);
    DraftRevisions::revise($this->company, $other, 1, [sourcedLine($this->cost, $this->receiptLines[0])]);

    $inDraft = DraftRevisions::revise($this->company, $this->draft, 1, [sourcedLine($this->cost, $this->receiptLines[1])]);
    expect(Issuing::run($this->company, Issuing::action($this->company, $other))->ok())->toBeTrue();
    $issued = DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, null)]);

    expect($inDraft->rejectionCode(''))->toBe('cost_already_billed')
        ->and($inDraft->data)->toMatchArray(['document_id' => $other, 'issued' => false, 'line' => 1])
        ->and($issued->rejectionCode(''))->toBe('cost_already_billed')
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

it('úprava větou zdroj vrátí zpět: koncept ho Báře ukáže a položka z volání ho nese', function () {
    DraftRevisions::revise($this->company, $this->draft, 1, [DraftRevisions::line(), sourcedLine($this->cost, $this->receiptLines[0])]);
    $facts = CompanyContext::run($this->company->id, fn () => InvoiceDraftFacts::of(Document::query()->findOrFail($this->draft)));
    $json = json_decode(substr($facts, strlen(InvoiceDraftFacts::PREFIX), strpos($facts, '}]}') + 3 - strlen(InvoiceDraftFacts::PREFIX)), true);

    $said = CompanyContext::run($this->company->id, fn () => SaidInvoiceLines::from([
        ['name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => 480, 'price_list_item_id' => null, 'vat_code' => null, 'cost_id' => $this->cost, 'receipt_line_id' => $this->receiptLines[0]],
        ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 500, 'price_list_item_id' => null, 'vat_code' => null, 'cost_id' => null, 'receipt_line_id' => null],
    ]));

    expect($json['lines'][0])->not->toHaveKey('cost_id')
        ->and($json['lines'][1])->toMatchArray(['cost_id' => $this->cost, 'receipt_line_id' => $this->receiptLines[0]])
        ->and([$said[0]->sourceCostId, $said[0]->sourceReceiptLineId])->toBe([$this->cost, $this->receiptLines[0]])
        ->and([$said[1]->sourceCostId, $said[1]->sourceReceiptLineId])->toBe([null, null])
        ->and(array_keys(SaidInvoiceLines::schema(sourced: true)['properties']))->toContain('cost_id', 'receipt_line_id')
        ->and(array_keys(SaidInvoiceLines::schema()['properties']))->not->toContain('cost_id');
});
