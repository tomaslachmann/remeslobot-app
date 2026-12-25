<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CancelCost\CancelCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Steps\AssistantStep;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReceiptTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;

/*
 * Náklady v deníku Co udělala Bára (#1546, story #65): zápis, doložení a odpojení účtenky, oprava, zrušení a obnovení
 * nákladu je krok „udělal“ se změnou (`cost_*`) a nákladem (`cost.id`, `cost.text` „částka, popis, zakázka“). Krok jde
 * přes sdílené rozhraní `DirectWriteStep` jako ostatní přímé zápisy (`DirectWriteStepLogTest`); čte se přes API deníku,
 * jak ho vidí řemeslník. Tah s fake modelem jde skutečným režimem řemeslník. „Teď“ je pondělí 23. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Bára zapíše náklad z věty | krok `cost_recorded`, „2 000 Kč, cesta, <zakázka>“ |
 * | zápis selže | žádný krok |
 * | totéž volání dvakrát, obnovený tah | krok jen jednou |
 * | účtenka z fotky (režie) | krok `cost_recorded` bez dodavatele a data |
 * | doložení a odpojení účtenky | `cost_receipt_attached`, `cost_receipt_detached` |
 * | částka podle účtenky | `cost_corrected` s částkou z účtenky; opakovaná oprava krok nemá (`ReadReceiptStep` pozná příkaz podle klíče výsledku) |
 * | oprava částky | `cost_corrected` s novou částkou; krok zápisu drží původní; oprava na totéž krok nemá |
 * | zrušení, obnovení | `cost_cancelled`, `cost_restored`; zrušení už zrušeného krok nemá |
 * | další tah | Bára má krok v historii s částkou „1 234,50 Kč“, ne v haléřích |
 * | cizí firma | deník firmy A jí vrátí 404, ve vlastním deníku krok nemá |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    $this->turns = ReceiptTurns::install();
    $this->scene = $this->turns->scene;
    $this->company = $this->scene->company->id;
    $worker = $this->scene->workerId;
    $this->token = UserContext::run($worker, fn () => app(AccessTokens::class)->issue($worker, new DeviceInfo((string) Str::uuid7(), 'ios')));
    $this->job = $this->turns->jobTitle();

    $this->record = fn (string $id = 'call_cost', array $input = []): Reply => Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId, 'overhead' => false, 'total' => 2000, 'currency' => 'CZK', 'description' => 'cesta', 'purchased_on' => '2026-11-20', ...$input,
    ], id: $id);
    $this->cancel = fn (string $cost, bool $restore = false): Reply => Reply::withToolCall(CancelCostTool::NAME, ['cost_id' => $cost, 'restore' => $restore]);
    $this->correct = fn (string $cost, int $total): Reply => Reply::withToolCall(ClarifyCostTool::NAME, [
        'cost_id' => $cost, 'supplier' => null, 'purchased_on' => null, 'total' => $total, 'currency' => null, 'job_id' => null, 'overhead' => false,
    ]);

    // Kroky nákladů, jak je čte řemeslník přes API, od nejnovějšího; kontrakt hlídá tvar odpovědi.
    $this->rows = function (): array {
        $response = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/steps")->assertOk();
        ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps');

        return array_values(array_filter($response->json('items'), fn (array $row) => str_starts_with($row['change'] ?? '', 'cost_')));
    };
    $this->changes = fn (): array => array_column(($this->rows)(), 'change');
    $this->texts = fn (): array => array_column(array_column(($this->rows)(), 'cost'), 'text');
});

afterEach(fn () => Turns::repairInserts());

it('zápis nákladu z věty je krok cost_recorded s částkou, popisem a zakázkou, bez data a s původem', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $rows = ($this->rows)();
    $cost = $this->turns->costIds()[0];
    $step = CompanyContext::run($this->company, fn () => AssistantStep::query()->where('result->change', 'cost_recorded')->sole());
    $command = CompanyContext::run($this->company, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'did', 'change' => 'cost_recorded', 'proposal' => null, 'message' => null, 'cost' => ['id' => $cost, 'text' => "2 000 Kč, cesta, {$this->job}", 'cancelled' => false]])
        ->and(json_encode($rows[0]))->not->toContain('2026-11-20')
        ->and($step->turn_id)->not->toBeNull()
        ->and($command)->toBe('App\Domain\Costs\Actions\RecordCost');
});

it('zápis, který selže, krok nemá', function () {
    $this->turns->turn('Přidej náklad za cestu.', [($this->record)(input: ['total' => -5])]);

    expect($this->turns->costIds())->toBe([])->and(($this->rows)())->toBe([]);
});

it('totéž volání dvakrát v jedné zprávě je jeden náklad a jeden krok', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)(), ($this->record)('call_cost_again')]);

    expect($this->turns->costIds())->toHaveCount(1)->and(($this->changes)())->toBe(['cost_recorded']);
});

it('tah, který spadl po zápisu, obnovený téže větou: jeden náklad a jeden krok', function () {
    FakeModel::swap([($this->record)(), Reply::withText('Hotovo.')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Přidej náklady za cestu k Novákovi 2000 Kč.']);
    Turns::breakTurnEnd();
    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    FakeModel::swap([($this->record)(), Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);

    expect($this->turns->costIds())->toHaveCount(1)->and(($this->changes)())->toBe(['cost_recorded']);
});

it('účtenka z fotky jako režie je krok cost_recorded bez dodavatele a data nákupu', function () {
    $file = $this->turns->png('hornbach');
    $this->turns->read($file, $this->turns->receipt());
    $rows = ($this->rows)();

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['change' => 'cost_recorded', 'cost' => ['id' => $this->turns->costIds()[0], 'text' => '1 234,50 Kč, režie', 'cancelled' => false]])
        ->and(json_encode($rows[0], JSON_UNESCAPED_UNICODE))->not->toContain('Hornbach')->not->toContain('2026-11-20');
});

it('doložení účtenky k nákladu z věty a její odpojení jsou kroky cost_receipt_attached a cost_receipt_detached', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->png('doklad-k-ceste');
    $reading = $this->turns->receipt(['total' => 200000, 'job' => 'job', 'job_id' => $this->scene->jobId]);
    $this->turns->read($file, $reading, said: 'Tady je účtenka k cestě.');
    $this->turns->read($file, input: ['mode' => 'detach'], said: 'Ta k cestě nepatří.');
    // Odpojení už odpojené fotky nic nezmění a krok nepřidá.
    $this->turns->read($file, input: ['mode' => 'detach'], said: 'Fakt k ní nepatří.');
    $rows = ($this->rows)();

    expect(array_column($rows, 'change'))->toBe(['cost_receipt_detached', 'cost_receipt_attached'])
        ->and(array_column($rows, 'cost'))->each->toBe(['id' => $trip, 'text' => "2 000 Kč, cesta, {$this->job}", 'cancelled' => false]);
});

it('částka přepsaná podle účtenky je krok cost_corrected s částkou z účtenky a opakovaná oprava krok nemá', function () {
    $trip = $this->turns->spoken(200000, 'cesta');
    $file = $this->turns->png('doklad-vyssi');
    $this->turns->turn('Přikládám doklad k té cestě.', [ReceiptTurns::call($file, ['cost_id' => $trip]), $this->turns->receipt(['total' => 210000])]);
    $this->turns->read($file, said: 'Vezmi to podle účtenky.');
    $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Fakt, podle účtenky.');
    $this->turns->read($file, input: ['mode' => 'use_receipt_amount'], said: 'Oprav částku podle účtenky.');

    expect(($this->changes)())->toBe(['cost_corrected', 'cost_receipt_attached'])
        ->and(($this->texts)())->toBe(["2 100 Kč, cesta, {$this->job}", "2 000 Kč, cesta, {$this->job}"]);
});

it('oprava částky je krok cost_corrected s novou částkou; krok zápisu drží původní a oprava na totéž krok nemá', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    $cost = $this->turns->costIds()[0];
    BlindFake::knows($cost, 'náklad z výsledku record_cost v dřívějším tahu (paměť nástrojů hlídá ToolMemoryCostsTest)');
    $this->turns->turn('Ta cesta byla za 2 500.', [($this->correct)($cost, 2500)]);
    $this->turns->turn('Ta cesta byla za 2 500, jak říkám.', [($this->correct)($cost, 2500)]);

    expect(($this->changes)())->toBe(['cost_corrected', 'cost_recorded'])
        ->and(($this->texts)())->toBe(["2 500 Kč, cesta, {$this->job}", "2 000 Kč, cesta, {$this->job}"]);
});

it('zrušení a obnovení nákladu jsou kroky cost_cancelled a cost_restored; zrušení už zrušeného krok nemá', function () {
    $trip = $this->turns->spoken(200000, 'cesta', job: false);
    $this->turns->turn('Tu cestu smaž, byl to omyl.', [($this->cancel)($trip)]);
    $this->turns->turn('Smaž ji, říkám.', [($this->cancel)($trip)]);
    $this->turns->turn('Vrať ji, omyl.', [($this->cancel)($trip, restore: true)]);
    $rows = ($this->rows)();

    expect(array_column($rows, 'change'))->toBe(['cost_restored', 'cost_cancelled'])
        ->and(array_column($rows, 'cost'))->each->toBe(['id' => $trip, 'text' => '2 000 Kč, cesta, režie', 'cancelled' => false]);
});

it('krok nákladu vidí jen jeho firma: cizí firmě deník vrátí 404 a v jejím deníku krok není', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 2000 Kč.', [($this->record)()]);
    ['token' => $other, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);

    $this->withToken($other)->getJson("/api/companies/{$this->company}/drawer/steps")->assertNotFound();
    $own = $this->withToken($other)->getJson("/api/companies/{$otherCompany}/drawer/steps")->assertOk()->json('items');

    expect($own)->toBe([])->and(($this->changes)())->toBe(['cost_recorded']);
});

it('krok nákladu má Bára v historii dalšího tahu s částkou v korunách jako výsledek nástroje, ne v haléřích', function () {
    $this->turns->turn('Přidej náklady za cestu k Novákovi 1234,50 Kč.', [($this->record)(input: ['total' => 1234.5])]);
    $next = $this->turns->turn('Díky.', []);
    $steps = array_values(array_filter(array_column(TradesmanTurns::subject($next->prompts()[0]->system)['conversation']['history'], 'step')));

    expect($steps)->toHaveCount(1)
        ->and($steps[0])->toMatchArray(['kind' => 'did', 'change' => 'cost_recorded', 'cost_id' => $this->turns->costIds()[0], 'total' => '1 234,50 Kč'])
        ->not->toHaveKey('currency');
});
