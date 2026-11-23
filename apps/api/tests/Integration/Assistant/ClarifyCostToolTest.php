<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

/*
 * Upřesnění nákladu z účtenky (#504 B2) přes šev tahu s fake modelem: účtenka má nejasné údaje, řemeslník je
 * řekne a Bára je doplní `clarify_cost`. Kód mění jen nejasné údaje a hlídá meze jako zápis; co řemeslník řekl,
 * pozná model (měří eval).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Queue::fake([ScanFileObject::class]);
    FileFixtures::bindRetention();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    // Náklad z účtenky s DPH 214,25 Kč, kterému chybí `$unclear` (údaje z nich jsou prázdné).
    $this->cost = function (array $unclear): string {
        $company = $this->scene->company;
        $file = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png((string) Str::uuid7())), 'company', $company->id, 'communication');
        $read = ['supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => 123450, 'currency' => 'CZK'];
        $value = fn (string $field) => in_array($field, $unclear, true) ? null : $read[$field];
        $result = CompanyActions::run($company, new RecordCost(
            CostOrigin::ReceiptPhoto, $file, null, $value('supplier'), $value('purchased_on'), $value('total'), $value('currency'), 21425, $unclear,
        ), actor: $this->scene->tradesman());
        expect($result->ok())->toBeTrue((string) $result->reason);

        return (string) $result->data['cost_id'];
    };

    // Řemeslník odpoví `$said` a Bára zavolá `clarify_cost` s `$input`.
    $this->clarify = function (array $input, string $said = 'Bylo to 1 234,50 a patří to k Novákové.'): FakeModel {
        $model = FakeModel::swap([
            Reply::withToolCall(ClarifyCostTool::NAME, ['supplier' => null, 'purchased_on' => null, 'total' => null, 'currency' => null, 'job_id' => null, 'overhead' => false, ...$input], id: 'call_clarify'),
            Reply::withText('Doplněno.'),
        ]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);

        return $model;
    };

    $this->row = fn (string $id): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $id)->first(['job_id', 'total', 'supplier', 'unclear_fields']));
});

afterEach(fn () => Turns::repairInserts());

it('řemeslník řekne částku a zakázku: Bára doplní jen nejasné údaje a náklad je jasný', function () {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 123450, 'job_id' => $this->scene->jobId]);

    expect(($this->row)($cost))->toBe(['job_id' => $this->scene->jobId, 'total' => 123450, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '[]'])
        ->and(ReplyTurns::results($model))->toBe([[ClarifyCostTool::CLARIFIED, false]])
        ->and(CompanyActions::events($this->scene->company, 'cost.clarified'))->toEqual([['type' => 'cost.clarified', 'aggregate_id' => $cost, 'payload' => [
            'job_id' => $this->scene->jobId, 'total' => 123450, 'currency' => 'czk', 'needs_clarification' => false,
        ]]]);
});

it('režie: účtenka k žádné zakázce nepatří, zakázka zůstane prázdná a přestane být nejasná', function () {
    $cost = ($this->cost)(['job']);

    ($this->clarify)(['cost_id' => $cost, 'overhead' => true], 'To je na dílnu, k žádné zakázce.');

    expect(($this->row)($cost))->toMatchArray(['job_id' => null, 'unclear_fields' => '[]']);
});

it('doplní jen část: zbytek zůstane nejasný a Bára dostane, co ještě chybí', function () {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 123450]);

    expect(($this->row)($cost)['unclear_fields'])->toBe('["job"]')
        ->and(ReplyTurns::results($model))->toBe([[ClarifyCostTool::CLARIFIED.sprintf(ClarifyCostTool::STILL_UNCLEAR, 'job'), false]]);
});

it('přečtený údaj ani nesmyslnou částku nepřepíše a Bára dostane důvod', function (array $input, string $reason) {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, ...$input]);

    expect(($this->row)($cost))->toBe(['job_id' => null, 'total' => null, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '["total", "job"]'])
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith($reason);
})->with([
    'přečtený dodavatel' => [['supplier' => 'OBI'], 'Tyhle údaje nejsou nejasné'],
    'částka nižší než DPH' => [['total' => 100], 'Částka musí být kladná'],
    'zakázka i režie' => [['job_id' => '00000000-0000-7000-8000-000000000000', 'overhead' => true], 'Zakázka je buď vybraná, nebo režie'],
    'nic' => [[], 'Pošli aspoň jeden nejasný údaj'],
]);

it('neznámý náklad nebo zakázka jiné firmy je chyba nástroje a nic se nezmění', function (Closure $input) {
    $cost = ($this->cost)(['job']);

    $model = ($this->clarify)($input->call($this, $cost));

    expect(($this->row)($cost)['unclear_fields'])->toBe('["job"]')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue();
})->with([
    'neznámý náklad' => fn (string $cost) => ['cost_id' => (string) Str::uuid7(), 'overhead' => true],
    'zakázka jiné firmy' => fn (string $cost) => ['cost_id' => $cost, 'job_id' => Appointments::scene(phone: '602999888')->jobId],
]);
