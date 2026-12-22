<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\OpenItems\Costs\UndecidedReceiptItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Costs\UndocumentedCostItems;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\CostCorrection;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\Cost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Events\CueSubject;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;

/*
 * Náklady ve složce zakázky (#1550, story #65 UC-10): jen fakta, jestli se ozvat, posoudí Bára.
 *
 * | Situace | Ve složce (`open_items`) |
 * |---|---|
 * | zakázka bez nákladů | nic |
 * | náklad z věty bez dokladu | `undocumented_costs` |
 * | řemeslník řekl „doklad nemám“, nebo je náklad zrušený | nic; „přece jen ho dodám“ ho vrátí |
 * | účtenka bez rozhodnutí o přeúčtování | `undecided_receipts` |
 * | „jen náklad“, nebo celá na faktuře | nic |
 * | část na faktuře | `partly_billed` a jména zbylých položek |
 * | víc nákladů nebo účtenek, než se vejde | poslední položka nese počet nevypsaných |
 * | složka firmy, režie, cizí firma | nic |
 * | „doklad nemám“ u nákladu s dokladem | odmítnuto, nic se nezapíše |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-20 10:00'));
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = DocumentDrafts::job($company);
    $this->act = fn ($action) => CompanyActions::run($company, $action, actor: $this->scene->tradesman());
    $this->spoken = fn (?string $job, string $description = 'Cesta pro dlažbu'): string => CompanyActions::string(($this->act)(new RecordCost(CostOrigin::Spoken, null, $job, null, null, 200000, 'CZK', null, [], $description))->data['cost_id'] ?? null, 'Náklad se nezapsal.');
    $this->receipt = function (array $items = [], string $photoName = 'Hornbach') use ($company): string {
        $photo = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($photoName)), 'company', $company->id, 'communication');
        $cost = CompanyActions::string(($this->act)(new RecordCost(CostOrigin::ReceiptPhoto, $photo, $this->job, 'Hornbach Brno', '2026-11-18', 84460, 'CZK', null, []))->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
        if ($items !== []) {
            ($this->act)(new RecordReceiptLines($cost, $photo, array_map(fn (string $name, int $index) => ['position' => $index + 1, 'name' => $name, 'quantity' => '1', 'unit' => 'package', 'unit_price' => 42230, 'total' => 42230, 'unclear' => []], $items, array_keys($items))));
        }

        return $cost;
    };
    $this->version = fn (string $id): int => CompanyContext::run($company->id, fn () => Cost::query()->findOrFail($id)->version);
    $this->items = function (?string $job = null) use ($company): array {
        $open = Dossiers::of($company, CueSubject::JOB, $job ?? $this->job, Appointments::at('2026-11-20 11:00'))['open_items'];

        return array_intersect_key($open, [UndocumentedCostItems::NAME => true, UndecidedReceiptItems::NAME => true]);
    };
    $this->clarify = fn (string $cost, array $input): ToolOutcome => RecordTools::call(
        RecordTools::run($this->scene, AssistantMode::Tradesman, Actor::assistantFor($company->id, $this->scene->workerId)),
        ClarifyCostTool::NAME, ['cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false, ...$input],
    );
});

it('zakázka bez nákladů a režie ve složce nic nemají', function () {
    ($this->spoken)(null, 'Telefon');

    expect(($this->items)())->toBe([]);
});

it('náklad bez dokladu je otevřená položka, po „doklad nemám“ zmizí a po odvolání se vrátí', function () {
    $cost = ($this->spoken)($this->job);
    $row = ['cost_id' => $cost, 'description' => 'Cesta pro dlažbu', 'purchased_on' => '2026-11-20', 'amount' => '2 000 Kč'];

    expect(($this->items)())->toBe([UndocumentedCostItems::NAME => [$row]]);

    $none = ($this->clarify)($cost, ['no_receipt' => true]);

    expect($none->isError)->toBeFalse($none->text)
        ->and($none->text)->toContain(CostCorrection::NO_RECEIPT)
        ->and(($this->items)())->toBe([]);

    $expected = ($this->clarify)($cost, ['no_receipt' => false]);

    expect($expected->text)->toContain(CostCorrection::RECEIPT_EXPECTED)
        ->and(($this->items)())->toBe([UndocumentedCostItems::NAME => [$row]]);
});

it('zrušený náklad ve složce není', function () {
    $cost = ($this->spoken)($this->job);
    expect(($this->act)(new CancelCost($cost))->ok())->toBeTrue();

    expect(($this->items)())->toBe([]);
});

it('nerozhodnutá účtenka je otevřená položka, po „jen náklad“ ne a „doklad nemám“ u ní neprojde', function () {
    $cost = ($this->receipt)();

    expect(($this->items)())->toBe([UndecidedReceiptItems::NAME => [['cost_id' => $cost, 'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-18', 'receipt_total' => '844,60 Kč']]]);

    $refused = ($this->act)(new CorrectCost($cost, ($this->version)($cost), noReceipt: true));

    expect($refused->rejectionCode(''))->toBe('has_receipt');

    expect(($this->act)(new CorrectCost($cost, ($this->version)($cost), costOnly: true))->ok())->toBeTrue()
        ->and(($this->items)())->toBe([]);
});

it('částečně přeúčtovaná účtenka jmenuje zbytek, celá na faktuře zmizí', function () {
    $cost = ($this->receipt)(['Lepidlo', 'Spárovačka']);
    $company = $this->scene->company;
    $file = CompanyContext::run($company->id, fn () => Cost::query()->findOrFail($cost)->file_id);
    [$glue, $grout] = CompanyContext::run($company->id, fn () => array_column(ReceiptLines::stored($cost, (string) $file), 'id'));
    DocumentDrafts::withDocumentDetails($company);
    $billed = fn (string $name, string $line): DraftLine => new DraftLine($name, '1', Unit::Package, 50000, null, 'said', sourceCostId: $cost, sourceReceiptLineId: $line);
    $draft = Issuing::draft($company, [$billed('Lepidlo', $glue)], DocumentDrafts::create($company, job: $this->job));

    expect(($this->items)()[UndecidedReceiptItems::NAME][0])->toMatchArray(['partly_billed' => true, 'unbilled_items' => ['Spárovačka']]);

    Issuing::draft($company, [$billed('Lepidlo', $glue), $billed('Spárovačka', $grout)], $draft);

    expect(($this->items)())->toBe([]);
});

it('co se do složky nevejde, řekne poslední položka počtem; když se vejde vše, počet chybí', function () {
    foreach (['Cesta', 'Parkování', 'Pronájem lešení'] as $description) {
        ($this->spoken)($this->job, $description);
    }
    // Tatáž fotka je tatáž účtenka, proto každá jiná.
    foreach (['první', 'druhá', 'třetí'] as $photo) {
        ($this->receipt)(photoName: $photo);
    }
    $of = fn (string $source, int $limit): array => CompanyContext::run($this->scene->company->id, fn () => app($source)->of(['job_id' => $this->job], now()->toImmutable(), $limit));

    foreach ([UndocumentedCostItems::class => 'more_costs_not_shown', UndecidedReceiptItems::class => 'more_receipts_not_shown'] as $source => $field) {
        expect(array_map(fn (array $item) => $item[$field] ?? null, $of($source, 1)))->toBe([2])
            ->and(array_map(fn (array $item) => $item[$field] ?? null, $of($source, 2)))->toBe([null, 1])
            ->and(array_map(fn (array $item) => $item[$field] ?? null, $of($source, 3)))->toBe([null, null, null]);
    }
});

it('náklady cizí firmy ani jiné zakázky ve složce nejsou a složka firmy je nenese', function () {
    ($this->spoken)($this->job);
    ($this->receipt)();
    $foreign = Companies::create('Cizí dlaždiči');
    $other = DocumentDrafts::job($this->scene->company);

    expect(($this->items)($other))->toBe([])
        ->and(Dossiers::of($this->scene->company, CueSubject::COMPANY, $this->scene->company->id)['open_items'] ?? [])
        ->not->toHaveKeys([UndocumentedCostItems::NAME, UndecidedReceiptItems::NAME])
        ->and(CompanyContext::run($foreign->id, fn () => app(UndocumentedCostItems::class)->of(['job_id' => $this->job], now()->toImmutable(), 20)))->toBe([])
        ->and(CompanyContext::run($foreign->id, fn () => app(UndecidedReceiptItems::class)->of(['job_id' => $this->job], now()->toImmutable(), 20)))->toBe([]);
});
