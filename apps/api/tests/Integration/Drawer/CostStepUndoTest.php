<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Costs\StepUndo\AttachedReceipt\AttachedReceiptUndo;
use App\Domain\Costs\StepUndo\CancelledCost\CancelledCostUndo;
use App\Domain\Costs\StepUndo\RecordedCost\RecordedCostUndo;
use App\Domain\Steps\Undo\StepUndos;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;

/*
 * Vrácení kroku nákladu z deníku (#1549, story #65 UC-5): `POST …/drawer/steps/{step}/undo` vrátí krok týmž příkazem,
 * jakým by to udělala Bára, a deník u kroku řekne, jestli vrátit jde (`undoable`). Kroky vznikají skutečným tahem
 * s fake modelem v režimu řemeslníka; čte a vrací se přes API, jak to dělá telefon. „Teď“ je pondělí 23. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | vrátit zápis nákladu | náklad zrušen (`cost.cancelled`), řádek `cost.cancelled` true a `undoable` false, nový krok nevznikne |
 * | vrátit zrušení nákladu | náklad obnoven, řádek `cost.cancelled` false |
 * | vrátit doložení účtenky | fotka odpojená, krok pak vrátit nejde |
 * | týž požadavek dvakrát (stejný klíč) | jednou provedeno, obě odpovědi stejné |
 * | už vrácené s novým klíčem | 422 `step_not_undoable` a věta varianty |
 * | oprava nákladu | `undoable` false, vrácení 422 s obecnou větou |
 * | cizí firma | 404, nic se nezmění |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company->id;
    $worker = $this->scene->workerId;
    $this->token = UserContext::run($worker, fn () => app(AccessTokens::class)->issue($worker, new DeviceInfo((string) Str::uuid7(), 'ios')));

    $this->record = fn (): Reply => Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 2000, 'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => '2026-11-20',
    ], id: 'call_cost');

    // Kroky nákladů, jak je čte řemeslník přes API, od nejnovějšího.
    $this->rows = function (): array {
        $response = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk();
        ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps');

        return array_values(array_filter($response->json('items'), fn (array $row) => str_starts_with($row['change'] ?? '', 'cost_')));
    };
    $this->row = fn (string $change): array => array_values(array_filter(($this->rows)(), fn (array $row) => $row['change'] === $change))[0];
    $this->undo = function (string $step, ?string $key = null, ?string $token = null, ?string $company = null): TestResponse {
        $response = $this->withToken($token ?? $this->token)
            ->postJson('/api/companies/'.($company ?? $this->company)."/drawer/steps/{$step}/undo", [], IdempotencyKey::header($key));
        ApiContract::matches($response, 'POST', '/companies/{company}/drawer/steps/{step}/undo');

        return $response;
    };
    $this->cancelled = fn (string $cost): bool => CompanyContext::run($this->company, fn () => DB::table('costs')->where('id', $cost)->value('cancelled_at') !== null);
});

afterEach(fn () => Turns::repairInserts());

it('vrácení zápisu nákladu náklad zruší, řádek to ukáže a nový krok nevznikne', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $cost = $this->turns->costIds()[0];
    $before = ($this->row)('cost_recorded');

    $after = ($this->undo)($before['id'])->assertOk()->json();

    expect($before)->toMatchArray(['undoable' => true, 'cost' => ['id' => $cost, 'text' => "2 000 Kč, cesta, {$this->turns->jobTitle()}", 'cancelled' => false]])
        ->and($after)->toMatchArray(['id' => $before['id'], 'change' => 'cost_recorded', 'undoable' => false])
        ->and($after['cost']['cancelled'])->toBeTrue()
        ->and(($this->cancelled)($cost))->toBeTrue()
        ->and(array_column(($this->rows)(), 'change'))->toBe(['cost_recorded'])
        ->and(($this->row)('cost_recorded'))->toBe($after);
});

it('vrácení zrušení nákladu ho obnoví, i když ho výpis ani hledání neukazují', function () {
    $trip = $this->turns->spoken(200000, 'cesta', job: false);
    $this->turns->turn('Tu cestu smaž, byl to omyl.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $trip, 'restore' => false])]);
    $step = ($this->row)('cost_cancelled');

    $after = ($this->undo)($step['id'])->assertOk()->json();

    expect($step)->toMatchArray(['undoable' => true, 'cost' => ['id' => $trip, 'text' => '2 000 Kč, cesta, režie', 'cancelled' => true]])
        ->and($after)->toMatchArray(['undoable' => false, 'cost' => ['id' => $trip, 'text' => '2 000 Kč, cesta, režie', 'cancelled' => false]])
        ->and(($this->cancelled)($trip))->toBeFalse()
        ->and(CompanyActions::events($this->scene->company, 'cost.restored'))->toHaveCount(1);
});

it('vrácení doložení účtenky fotku od nákladu odpojí a pak už krok vrátit nejde', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->png('doklad-k-ceste');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Tady je účtenka k cestě.');
    $step = ($this->row)('cost_receipt_attached');

    $after = ($this->undo)($step['id'])->assertOk()->json();
    $again = ($this->undo)($step['id'])->assertUnprocessable();

    expect($step['undoable'])->toBeTrue()
        ->and($after['undoable'])->toBeFalse()
        ->and(CompanyContext::run($this->company, fn () => DB::table('costs')->where('id', $trip)->value('file_id')))->toBeNull()
        ->and($this->turns->events('detached'))->toHaveCount(1)
        ->and($again->json())->toMatchArray(['code' => StepUndos::NOT_UNDOABLE, 'message' => AttachedReceiptUndo::NOT_ATTACHED]);
});

it('týž požadavek dvakrát se stejným klíčem náklad zruší jednou a vrátí totéž', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $step = ($this->row)('cost_recorded')['id'];
    $key = (string) Str::uuid7();

    $first = ($this->undo)($step, $key)->assertOk()->json();
    $second = ($this->undo)($step, $key)->assertOk()->json();

    expect($second)->toBe($first)
        ->and(CompanyActions::events($this->scene->company, 'cost.cancelled'))->toHaveCount(1);
});

it('vrácené znovu s novým klíčem odmítne větou a nic nezmění; obnovení se nevrací', function () {
    $trip = $this->turns->spoken(200000, 'cesta', job: false);
    $this->turns->turn('Tu cestu smaž, byl to omyl.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $trip, 'restore' => false])]);
    $this->turns->turn('Vrať ji, omyl.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $trip, 'restore' => true])]);
    $this->turns->turn('Tu cestu přece jen smaž.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $trip, 'restore' => false])]);
    // Od nejnovějšího: druhé zrušení, pak první; obě jdou vrátit, dokud je náklad zrušený.
    $cancels = array_values(array_filter(($this->rows)(), fn (array $row) => $row['change'] === 'cost_cancelled'));

    ($this->undo)($cancels[0]['id'])->assertOk();
    $refused = ($this->undo)($cancels[1]['id'])->assertUnprocessable();

    expect(array_column($cancels, 'undoable'))->toBe([true, true])
        ->and($refused->json())->toMatchArray(['code' => StepUndos::NOT_UNDOABLE, 'message' => CancelledCostUndo::NOT_CANCELLED])
        ->and(array_column(array_column(($this->rows)(), 'cost'), 'cancelled'))->each->toBeFalse()
        ->and(($this->undo)(($this->row)('cost_restored')['id'])->assertUnprocessable()->json('message'))->toBe(StepUndos::NOT_UNDOABLE_TEXT);
});

it('zápis už zrušeného nákladu vrátit nejde: řádek to ví a server odmítne větou', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $cost = $this->turns->costIds()[0];
    BlindFake::knows($cost, 'náklad z výsledku record_cost v dřívějším tahu (paměť nástrojů hlídá ToolMemoryCostsTest)');
    $this->turns->turn('Ten náklad smaž.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $cost, 'restore' => false])]);
    $recorded = ($this->row)('cost_recorded');

    expect($recorded['undoable'])->toBeFalse()
        ->and(($this->undo)($recorded['id'])->assertUnprocessable()->json())->toMatchArray(['code' => StepUndos::NOT_UNDOABLE, 'message' => RecordedCostUndo::ALREADY_CANCELLED])
        ->and(CompanyActions::events($this->scene->company, 'cost.cancelled'))->toHaveCount(1);
});

it('oprava nákladu se vrátit nedá: undoable false a vrácení odmítne obecnou větou', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $this->turns->turn('Ta cesta byla za 2 500.', [Reply::withToolCall(ClarifyCostTool::NAME, [
        'cost_id' => $trip, 'supplier' => null, 'purchased_on' => null, 'total' => 2500, 'currency' => null, 'job_id' => null, 'overhead' => false,
    ])]);
    $corrected = ($this->row)('cost_corrected');

    expect($corrected['undoable'])->toBeFalse()
        ->and(($this->undo)($corrected['id'])->assertUnprocessable()->json())->toMatchArray(['code' => StepUndos::NOT_UNDOABLE, 'message' => StepUndos::NOT_UNDOABLE_TEXT]);
});

it('cizí firma krok nevrátí: 404 a náklad platí dál', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $step = ($this->row)('cost_recorded')['id'];
    ['token' => $other, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);

    ($this->undo)($step, token: $other)->assertNotFound();
    ($this->undo)($step, token: $other, company: $otherCompany)->assertNotFound();

    expect(($this->cancelled)($this->turns->costIds()[0]))->toBeFalse()->and(($this->row)('cost_recorded')['undoable'])->toBeTrue();
});
