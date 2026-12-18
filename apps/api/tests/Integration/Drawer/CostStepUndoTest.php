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
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Events\QueryExecuted;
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
use Tests\Support\Companies;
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
 * | cizí firma, cizí rozhovor téže firmy | 404, nic se nezmění |
 * | týž klíč u jiného kroku | 409 `idempotency_key_reused`, nic se nezmění |
 * | opakování doložení po odpojení (stejný klíč) | 200 a týž krok, i když už vrátit nejde |
 * | krok doložení bez události, krok bez `cost_id` | `undoable` false a 422 `step_not_undoable`, ne 500 |
 * | víc kroků nákladů na stránce | počet čtení deníku se s počtem kroků nemění |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company->id;
    $worker = $this->scene->workerId;
    $this->token = UserContext::run($worker, fn () => app(AccessTokens::class)->issue($worker, new DeviceInfo((string) Str::uuid7(), 'ios')));

    $this->record = fn (string $description = 'cesta', int $total = 2000): Reply => Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => $total, 'currency' => 'CZK', 'description' => $description, 'purchased_on' => '2026-11-20',
    ], id: 'call_cost_'.$description);
    // Další zápis nákladu větou: tah s jiným popisem, tedy další krok `cost_recorded` v deníku.
    $this->recordMore = fn (string $description, int $total) => $this->turns->turn("Přidej náklady za {$description} {$total} Kč.", [($this->record)($description, $total)]);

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

it('krok z cizího rozhovoru téže firmy vrátit nejde: 404 a náklad platí dál', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $step = ($this->row)('cost_recorded')['id'];
    ['token' => $colleague, 'user' => $user] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $user, 'member');

    ($this->undo)($step, token: $colleague)->assertNotFound();

    expect(($this->cancelled)($this->turns->costIds()[0]))->toBeFalse();
});

it('týž klíč u jiného kroku je konflikt klíče a nic se nezmění', function () {
    $trip = $this->turns->spoken(200000, 'cesta', job: false);
    $this->turns->turn('Tu cestu smaž, byl to omyl.', [Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $trip, 'restore' => false])]);
    ($this->recordMore)('ubytování', 3000);
    $recorded = ($this->row)('cost_recorded');
    $cancelled = ($this->row)('cost_cancelled');
    $key = (string) Str::uuid7();

    ($this->undo)($cancelled['id'], $key)->assertOk();
    $other = ($this->undo)($recorded['id'], $key);

    expect($other->status())->toBeGreaterThanOrEqual(400)
        ->and($other->json('code'))->toBe('idempotency_key_reused')
        ->and(CompanyActions::events($this->scene->company, 'cost.cancelled'))->toHaveCount(1);
});

it('opakování doložení účtenky stejným klíčem po odpojení vrátí totéž, nové odmítne', function () {
    $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->png('doklad-k-ceste');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Tady je účtenka k cestě.');
    $step = ($this->row)('cost_receipt_attached')['id'];
    $key = (string) Str::uuid7();

    $first = ($this->undo)($step, $key)->assertOk()->json();
    $replay = ($this->undo)($step, $key)->assertOk()->json();

    expect($replay)->toBe($first)
        ->and($this->turns->events('detached'))->toHaveCount(1)
        ->and(($this->undo)($step)->assertUnprocessable()->json('message'))->toBe(AttachedReceiptUndo::NOT_ATTACHED);
});

it('krok doložení bez události doložení a krok nákladu bez cost_id: undoable false a 422, ne 500', function () {
    ($this->recordMore)('cesta', 2000);
    ($this->recordMore)('ubytování', 3000);
    [$noEvent, $noCost] = array_column(($this->rows)(), 'id');
    // Krok upraví vlastník databáze (aplikace kroky jen zapisuje); kroky jsou tak, jak je zapsal tah, jen se změnou výsledku.
    $change = function (string $step, string $field, mixed $value): void {
        $table = DB::connection(Connections::OWNER)->table('assistant_steps')->where('id', $step);
        $result = json_decode((string) $table->value('result'), true);
        $value === null ? $result = array_diff_key($result, [$field => 1]) : $result[$field] = $value;
        $table->update(['result' => json_encode($result)]);
    };
    $change($noEvent, 'change', 'cost_receipt_attached');
    $change($noCost, 'cost_id', null);
    $rows = array_column(($this->rows)(), null, 'id');

    expect($rows[$noEvent]['undoable'])->toBeFalse()
        ->and($rows[$noCost]['undoable'])->toBeFalse()
        ->and(($this->undo)($noEvent)->assertUnprocessable()->json('code'))->toBe(StepUndos::NOT_UNDOABLE)
        ->and(($this->undo)($noCost)->assertUnprocessable()->json('message'))->toBe(RecordedCostUndo::GONE)
        ->and(CompanyActions::events($this->scene->company, 'cost.cancelled'))->toHaveCount(0);
});

it('počet čtení deníku se s počtem kroků nákladů nemění', function () {
    $reads = function (): int {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, ' from ')) {
                $count++;
            }
        });
        $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk();

        return $count;
    };
    ($this->recordMore)('cesta', 2000);
    $file = $this->turns->png('doklad-k-ceste');
    $this->turns->read($file, $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]), said: 'Tady je účtenka k cestě.');
    $few = $reads();

    ($this->recordMore)('ubytování', 3000);
    ($this->recordMore)('materiál', 4000);
    $many = $reads();

    expect(count(($this->rows)()))->toBeGreaterThanOrEqual(4)
        ->and($many)->toBe($few);
});
