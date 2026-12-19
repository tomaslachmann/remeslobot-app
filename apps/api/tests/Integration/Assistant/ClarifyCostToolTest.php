<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Tools\ClarifyCost\ClarifyCostTool;
use App\Domain\Assistant\Tools\ClarifyCost\CostCorrection;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Costs\Actions\ClarifyCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Costs\Events\CostClarified;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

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
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; v rozhovoru ji Bára má z hledání nebo z open_jobs výsledku read_receipt, test ten krok vynechává');

    // Náklad z účtenky s DPH 214,25 Kč, kterému chybí `$unclear` (údaje z nich jsou prázdné).
    $this->cost = function (array $unclear, ?string $job = null): string {
        $company = $this->scene->company;
        $file = app(Files::class)->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png((string) Str::uuid7())), 'company', $company->id, 'communication');
        $read = ['supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => 123450, 'currency' => 'CZK'];
        $value = fn (string $field) => in_array($field, $unclear, true) ? null : $read[$field];
        $result = CompanyActions::run($company, new RecordCost(
            CostOrigin::ReceiptPhoto, $file, $job, $value('supplier'), $value('purchased_on'), $value('total'), $value('currency'), 21425, $unclear,
        ), actor: $this->scene->tradesman());
        expect($result->ok())->toBeTrue((string) $result->reason);

        $cost = (string) $result->data['cost_id'];
        BlindFake::knows($cost, 'náklad z účtenky z přípravy testu; v rozhovoru je cost_id ve výsledku read_receipt (paměť nástrojů, ToolMemoryCostsTest)');

        return $cost;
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

    $this->job = fn (): array => ['id' => $this->scene->jobId, 'title' => (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('jobs')->where('id', $this->scene->jobId)->value('title'))];

    $this->row = fn (string $id): array => (array) CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->where('id', $id)->first(['job_id', 'total', 'supplier', 'unclear_fields']));
});

afterEach(fn () => Turns::repairInserts());

it('řemeslník řekne částku a zakázku: Bára doplní jen nejasné údaje a náklad je jasný', function () {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 1234.5, 'job_id' => $this->scene->jobId]);

    expect(($this->row)($cost))->toBe(['job_id' => $this->scene->jobId, 'total' => 123450, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '[]'])
        ->and(ReplyTurns::results($model))->toBe([[sprintf(ClarifyCostTool::CLARIFIED, json_encode([
            'supplier' => 'Hornbach Brno', 'purchased_on' => '2026-11-20', 'total' => '1 234,50 Kč', 'vat' => '214,25 Kč', 'job' => ($this->job)(),
        ], JSON_UNESCAPED_UNICODE)), false]])
        ->and(CompanyActions::events($this->scene->company, 'cost.clarified'))->toEqual([['type' => 'cost.clarified', 'aggregate_id' => $cost, 'payload' => [
            'job_id' => $this->scene->jobId, 'total' => 123450, 'currency' => 'czk', 'needs_clarification' => false, 'fields' => ['total', 'job'],
        ]]]);
});

it('částku bere jako číslo, jak zní, převede ji jednou a výsledek nese zapsanou částku slovy (#2080)', function () {
    $cost = ($this->cost)(['total']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 250], 'Bylo to 250.');

    expect(($this->row)($cost)['total'])->toBe(25000)
        ->and(ReplyTurns::results($model)[0][0])->toContain('"total":"250 Kč"');
});

it('tentýž údaj podruhé upřesnit nejde: doplněný údaj už není nejasný', function () {
    $cost = ($this->cost)(['total', 'job']);
    ($this->clarify)(['cost_id' => $cost, 'total' => 1234.5]);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 999], 'Vlastně to bylo 999.');

    expect(($this->row)($cost)['total'])->toBe(123450)
        ->and(ReplyTurns::results($model)[0])->toBe(['Tyhle údaje nejsou nejasné a upřesnit nejdou: total. Pošli znovu jen nejasné (job), ostatní null.', true]);
});

it('jisté údaje se stejnou hodnotou, jaká na nákladu je, nejsou změna: doplní se jen nejasné a chyba není (#1664)', function () {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)([
        'cost_id' => $cost, 'supplier' => ' Hornbach Brno ', 'purchased_on' => '2026-11-20', 'currency' => 'CZK', 'total' => 1234.5, 'job_id' => $this->scene->jobId,
    ]);

    expect(($this->row)($cost))->toBe(['job_id' => $this->scene->jobId, 'total' => 123450, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '[]'])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Náklad je upřesněný.')
        ->and(array_column(CompanyActions::events($this->scene->company, 'cost.clarified'), 'payload'))->toEqual([[
            'job_id' => $this->scene->jobId, 'total' => 123450, 'currency' => 'czk', 'needs_clarification' => false, 'fields' => ['total', 'job'],
        ]]);
});

it('jistý údaj s jinou hodnotou odmítne jako dřív a nic nezapíše, ani nejasné poslané s ním', function (array $input) {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 1234.5, ...$input]);

    expect(($this->row)($cost))->toBe(['job_id' => null, 'total' => null, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '["total", "job"]'])
        ->and(ReplyTurns::results($model))->toBe([['Tyhle údaje nejsou nejasné a upřesnit nejdou: '.array_key_first($input).'. Pošli znovu jen nejasné (total, job), ostatní null.', true]])
        ->and(CompanyActions::events($this->scene->company, 'cost.clarified'))->toBe([]);
})->with([
    'dodavatel' => [['supplier' => 'Hornbach Praha']],
    'den nákupu' => [['purchased_on' => '2026-11-21']],
    'měna' => [['currency' => 'EUR']],
]);

it('jistá částka nebo zakázka ve stejné hodnotě projde, v jiné se odmítne a nic se nezapíše', function (array $unclear, bool $job, Closure $input, ?string $settled) {
    $cost = ($this->cost)($unclear, $job ? $this->scene->jobId : null);
    $before = ($this->row)($cost);

    $input = $input->call($this);
    if (isset($input['job_id'])) {
        BlindFake::knows($input['job_id'], 'jiná zakázka firmy, kterou řemeslník řekl; Bára ji má z hledání, test ten krok vynechává');
    }

    $model = ($this->clarify)(['cost_id' => $cost, ...$input]);

    // Jiná jistá zakázka s nejasným údajem: nic se nezmění a Bára dostane, že zakázku přeřadí samostatně (review #2134 L2).
    $moved = $settled === 'job';
    expect(ReplyTurns::results($model)[0])->toBe($settled === null ? [ReplyTurns::results($model)[0][0], false] : [
        ($moved ? CostCorrection::NOT_CHANGED : '').'Tyhle údaje nejsou nejasné a upřesnit nejdou: '.$settled.'. Pošli znovu jen nejasné ('.implode(', ', $unclear).'), ostatní null.'.($moved ? CostCorrection::JOB_SEPARATELY : ''), true,
    ])
        ->and(($this->row)($cost))->toBe($settled === null ? [...$before, 'unclear_fields' => '[]', ...($job ? [] : ['job_id' => null]), 'total' => 123450] : $before);
})->with([
    'stejná jistá částka, režie' => [['job'], false, fn () => ['total' => 1234.5, 'overhead' => true], null],
    // O 50 haléřů níž i výš: chytí porovnání po korunách useknutím i zaokrouhlením.
    'jistá částka o 50 haléřů níž' => [['job'], false, fn () => ['total' => 1234, 'overhead' => true], 'total'],
    'jistá částka o 50 haléřů výš' => [['job'], false, fn () => ['total' => 1235, 'overhead' => true], 'total'],
    'stejná jistá zakázka, částka' => [['total'], true, fn () => ['total' => 1234.5, 'job_id' => $this->scene->jobId], null],
    'jiná jistá zakázka' => [['total'], true, fn () => ['total' => 1234.5, 'job_id' => Jobs::create($this->scene->company, People::create($this->scene->company, 'Jiná zákaznice', '+420602555997'), 'Jiná zakázka')], 'job'],
]);

it('u jisté režie rozporný vstup (zakázka i režie) odmítne, ne jako beze změny', function () {
    $cost = ($this->cost)(['total']);

    $model = ($this->clarify)(['cost_id' => $cost, 'job_id' => $this->scene->jobId, 'overhead' => true]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Zakázka je buď vybraná, nebo režie')
        ->and(($this->row)($cost)['unclear_fields'])->toBe('["total"]');
});

it('jen jisté údaje se stejnou hodnotou: nic se nezmění a výsledek to Báře řekne', function () {
    $cost = ($this->cost)(['total']);

    $model = ($this->clarify)(['cost_id' => $cost, 'supplier' => 'Hornbach Brno', 'overhead' => true], 'Je to z Hornbachu v Brně, na dílnu.');

    expect(($this->row)($cost))->toBe(['job_id' => null, 'total' => null, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '["total"]'])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith('Nic se nezměnilo: poslané údaje už na nákladu takhle jsou.')
        ->and(ReplyTurns::results($model)[0][0])->toContain(sprintf(ReceiptOutcomeText::UNCLEAR, 'total'))
        ->and(CompanyActions::events($this->scene->company, 'cost.clarified'))->toBe([]);
});

it('režie: účtenka k žádné zakázce nepatří, zakázka zůstane prázdná a přestane být nejasná', function () {
    $cost = ($this->cost)(['job']);

    ($this->clarify)(['cost_id' => $cost, 'overhead' => true], 'To je na dílnu, k žádné zakázce.');

    expect(($this->row)($cost))->toMatchArray(['job_id' => null, 'unclear_fields' => '[]']);
});

it('doplní jen část: zbytek zůstane nejasný a Bára dostane, co ještě chybí', function () {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, 'total' => 1234.5]);

    expect(($this->row)($cost)['unclear_fields'])->toBe('["job"]')
        ->and(ReplyTurns::results($model)[0][0])->toEndWith(sprintf(ReceiptOutcomeText::UNCLEAR, 'job').sprintf(ReceiptOutcomeText::OPEN_JOBS, json_encode([[...($this->job)(), 'customer_name' => null]], JSON_UNESCAPED_UNICODE)));
});

it('přečtený údaj ani nesmyslnou částku nepřepíše a Bára dostane důvod', function (array|Closure $input, string $reason) {
    $cost = ($this->cost)(['total', 'job']);

    $model = ($this->clarify)(['cost_id' => $cost, ...($input instanceof Closure ? $input->call($this) : $input)]);

    expect(($this->row)($cost))->toBe(['job_id' => null, 'total' => null, 'supplier' => 'Hornbach Brno', 'unclear_fields' => '["total", "job"]'])
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith($reason);
})->with([
    'přečtený dodavatel' => [['supplier' => 'OBI'], 'Tyhle údaje nejsou nejasné'],
    'částka nižší než DPH' => [['total' => 1], 'Částka musí být kladná'],
    'zakázka i režie' => [fn () => ['job_id' => $this->scene->jobId, 'overhead' => true], 'Zakázka je buď vybraná, nebo režie'],
    // Číslo hlídá schéma nástroje dřív, než nástroj běží (review #1442 L4); převod a jeho meze nástroj (#2080).
    'částka se třemi desetinnými místy' => [['total' => 1234.505], ClarifyCostTool::INVALID_TOTAL],
    'záporná částka' => [['total' => -1234.5], ClarifyCostTool::INVALID_TOTAL],
    'částka jako text' => [['total' => '1234.5'], ToolInputStep::INVALID_INPUT],
    'nic' => [[], 'Pošli aspoň jeden nejasný údaj'],
]);

it('neznámý náklad nebo zakázka, kterou ve firmě nenajde, je chyba nástroje s vlastní radou a nic se nezmění', function (Closure $input, string $text) {
    $cost = ($this->cost)(['job']);

    $input = $input->call($this, $cost);
    array_map(fn (string $id) => BlindFake::knows($id, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout'), array_filter([$input['cost_id'], $input['job_id'] ?? null], 'is_string'));

    $model = ($this->clarify)($input);

    expect(($this->row)($cost)['unclear_fields'])->toBe('["job"]')
        ->and(ReplyTurns::results($model))->toBe([[$text, true]]);
})->with([
    'neznámý náklad' => [fn (string $cost) => ['cost_id' => (string) Str::uuid7(), 'overhead' => true], ClarifyCostTool::NOT_FOUND],
    'zakázka jiné firmy' => [fn (string $cost) => ['cost_id' => $cost, 'job_id' => Appointments::scene(phone: '602999888')->jobId], ClarifyCostTool::NO_JOB],
    'neexistující zakázka' => [fn (string $cost) => ['cost_id' => $cost, 'job_id' => (string) Str::uuid7()], ClarifyCostTool::NO_JOB],
    'zakázka, která není UUID' => [fn (string $cost) => ['cost_id' => $cost, 'job_id' => 'Koupelna Nováková'], ClarifyCostTool::NO_JOB],
]);

it('akce sama: cost_id, které není UUID, je nenalezený náklad, ne chyba databáze', function () {
    expect(fn () => CompanyActions::run($this->scene->company, new ClarifyCost('uctenka-1', total: 123450), actor: $this->scene->tradesman()))
        ->toThrow(ModelNotFoundException::class);
});

it('cost.clarified nese jen kódy doplněných údajů, každý jednou, ne jejich hodnoty', function () {
    $fields = (new CostClarified)->payload()['fields'];

    expect($fields->accepts(['total', 'job']))->toBeTrue()
        ->and($fields->accepts([]))->toBeTrue()
        ->and($fields->accepts(['total', 'total']))->toBeFalse()
        ->and($fields->accepts(['Hornbach Brno']))->toBeFalse()
        ->and($fields->accepts(['total' => 'total']))->toBeFalse()
        ->and($fields->accepts('total'))->toBeFalse();
});
