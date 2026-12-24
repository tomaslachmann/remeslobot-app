<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Calendar\Actions\RecordBusyTime;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Obsazeno z věty řemeslníka (#313). „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16, zaměření hodina.
 * Pátek je 13. 11. Důvod obsazení nástroj nezná a do tabulky ani do zákaznického tahu se nedostane.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    $this->say = fn (array $input, string $said = 'V pátek mám doktora.'): FakeModel => TradesmanTurns::ask($this->scene, $said, [
        Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30', ...$input]),
        Reply::withText('Zapsala jsem to.'),
    ]);

    $this->rows = fn (?Appointments $scene = null): array => CompanyContext::run(($scene ?? $this->scene)->company->id, fn () => DB::table('busy_times')
        ->selectRaw("source, membership_id, to_char(lower(during) at time zone 'Europe/Prague', 'YYYY-MM-DD HH24:MI') as starts, to_char(upper(during) at time zone 'Europe/Prague', 'YYYY-MM-DD HH24:MI') as ends")
        ->orderByRaw('lower(during)')->get()->map(fn (object $row) => (array) $row)->all());

    // Délka zapsaného obsazení v hodinách (rozdíl okamžiků, ne místních hodin).
    $this->hours = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')
        ->selectRaw('round(extract(epoch from upper(during) - lower(during)) / 3600, 2)::float as hours')
        ->orderByRaw('lower(during)')->pluck('hours')->all());

    // Zákazník scény napíše novou zprávu a v tahu model zavolá `list_free_slots` na pátek; vrátí model tahu.
    $this->customerAsks = function (Appointments $scene, string $phone = '777123456'): FakeModel {
        Rooms::sms($scene->company, $phone, 'Máte v pátek čas?');
        $model = FakeModel::swap([
            Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-13', 'to' => '2026-11-13'], id: 'call_slots'),
            Reply::withText('Předám to.'),
            ReplyTurns::forcedFails(),
        ]);
        $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
        Turns::run($scene->company, $room);

        return $model;
    };

    $this->windows = fn (FakeModel $model): array => array_map(
        fn (array $window) => substr($window['starts_at'], 11, 5).'-'.substr($window['ends_at'], 11, 5),
        json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body']['windows'],
    );
});

afterEach(fn () => Turns::repairInserts());

it('zapíše čas od–do členství řemeslníka a Bára řekne, co zapsala', function () {
    $model = ($this->say)([]);

    $membership = CompanyContext::run($this->scene->company->id, fn () => DB::table('memberships')->where('user_id', $this->scene->workerId)->value('id'));
    expect(($this->rows)())->toBe([['source' => 'said', 'membership_id' => $membership, 'starts' => '2026-11-13 09:00', 'ends' => '2026-11-13 10:30']])
        ->and(ReplyTurns::results($model))->toBe([[
            'Obsazený čas je zapsaný. Zákazníkům se nenabízí a nikdo neuvidí důvod. Řekni řemeslníkovi, co přesně jsi zapsala. Id záznamu pro případné zrušení (entry_id): '.CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->value('id')).'.',
            false,
        ]])
        ->and(CompanyActions::events($this->scene->company, 'calendar.busy_time_recorded'))->toHaveCount(1);
});

it('celý den je od půlnoci do půlnoci pásma firmy a okno se v něm nenabídne', function () {
    ($this->say)(['all_day' => true, 'from_time' => null, 'to_time' => null]);

    $rows = ($this->rows)();
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['starts' => '2026-11-13 00:00', 'ends' => '2026-11-14 00:00'])
        ->and(($this->windows)(($this->customerAsks)($this->scene)))->toBe([]);
});

it('opakované volání z téže zprávy nevytvoří duplicitu, jiná zpráva zapíše zvlášť', function () {
    $call = Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30']);
    $model = TradesmanTurns::ask($this->scene, 'V pátek mám doktora.', [
        new Reply([...$call->content, ...$call->content], StopReason::ToolCall, $call->usage),
        Reply::withText('Zapsala jsem to.'),
    ]);

    expect(($this->rows)())->toHaveCount(1)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith('Obsazený čas už je zapsaný, nic nového se nezapsalo.')
        ->and(CompanyActions::events($this->scene->company, 'calendar.busy_time_recorded'))->toHaveCount(1);

    ($this->say)([], 'Ještě jednou, v pátek doktor.');
    expect(($this->rows)())->toHaveCount(2);
});

it('neplatný tvar nebo pořadí se nezapíše a výsledek vede Báru k opravě', function (array $input, string $text) {
    $model = ($this->say)($input);

    [$result, $error] = ReplyTurns::results($model)[0];
    expect(($this->rows)())->toBe([])
        ->and($error)->toBeTrue()
        ->and($result)->toContain($text);
})->with([
    'konec před začátkem' => [['from_time' => '11:00', 'to_time' => '10:00'], RecordBusyTimeTool::INVALID_TIMES],
    'nulová délka' => [['from_time' => '09:00', 'to_time' => '09:00'], RecordBusyTimeTool::INVALID_TIMES],
    'chybí konec' => [['to_time' => null], RecordBusyTimeTool::INVALID_TIMES],
    'čas bez tvaru' => [['from_time' => 'ráno'], RecordBusyTimeTool::INVALID_TIMES],
    'celý den s časy' => [['all_day' => true], RecordBusyTimeTool::INVALID_TIMES],
    'den neexistuje' => [['date' => '2026-02-30'], 'Takový den v kalendáři není'],
    'už skončilo' => [['date' => '2026-11-09', 'from_time' => '08:00', 'to_time' => '09:00'], 'už skončil'],
    'příliš daleko' => [['date' => '2028-01-01'], 'dní dopředu'],
]);

it('obsazený čas zákazníkovi ubere z volných oken, den bez obsazení zůstane', function () {
    $before = ($this->windows)(($this->customerAsks)($this->scene));
    ($this->say)([]);
    $after = ($this->windows)(($this->customerAsks)($this->scene));

    expect($before)->toBe(['08:00-16:00'])
        ->and($after)->toBe(['08:00-09:00', '10:30-16:00']);
});

it('zákaznický tah vidí jen obsazený čas, ne důvod, a nástroj zápisu nemá', function () {
    ($this->say)([], 'V pátek od devíti do půl jedenácté mám doktora kvůli zubům.');

    $model = ($this->customerAsks)($this->scene);
    $sent = json_encode(array_map(fn (Prompt $prompt) => [$prompt->system, $prompt->messages], $model->prompts()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $tools = array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode(AssistantMode::Customer));

    expect($sent)->not->toContain('doktor')->not->toContain('zubům')
        ->and(ReplyTurns::results($model)[0][0])->not->toContain('doktor')
        ->and($tools)->not->toContain(RecordBusyTimeTool::NAME)
        ->and(json_encode(($this->rows)()))->not->toContain('doktor')
        ->and(json_encode(CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->get())))->not->toContain('doktor');
});

it('cizí firma obsazení nevidí a její okna se nezměnila', function () {
    $other = Appointments::scene(phone: '602999888');
    ($this->say)([]);

    expect(($this->rows)($other))->toBe([])
        ->and(($this->windows)(($this->customerAsks)($other, '602999888')))->toBe(['08:00-16:00']);
});

it('domluvený termín v tom čase nepřesune ani nezruší a nástroj ho vrátí modelu', function () {
    $appointment = $this->scene->agreed(Appointments::slot('2026-11-13 09:30'));
    Turns::drainEvents();

    $model = ($this->say)([]);

    [$text] = ReplyTurns::results($model)[0];
    expect($text)->toContain('už jsou tyto termíny:')
        ->toContain($appointment)
        ->toContain('2026-11-13T09:30:00+01:00')
        ->and(($this->rows)())->toHaveCount(1)
        ->and($this->scene->load($appointment)->state->value)->toBe('agreed');
});

it('akce odmítne cizí aktér i zákazník a nic nezapíše', function (Closure $actor, string $code) {
    $during = new TimeRange(CarbonImmutable::now()->addDay(), CarbonImmutable::now()->addDay()->addHour());

    $result = CompanyActions::run($this->scene->company, new RecordBusyTime($this->scene->workerId, $during), actor: $actor($this->scene));

    expect($result->rejectionCode('unknown'))->toBe($code)
        ->and(($this->rows)())->toBe([]);
})->with([
    'jiný člen' => [fn (Appointments $scene) => Actor::tradesman($scene->company->id, (string) Str::uuid()), 'own_busy_time_only'],
    'zákazník' => [fn (Appointments $scene) => $scene->customer(), 'forbidden_for_customer'],
    'systém' => [fn (Appointments $scene) => $scene->system(), 'own_busy_time_only'],
]);

it('strict schéma obsazení se vejde bez neodhadovaných omezení a patří jen řemeslníkovi', function () {
    $tool = app(RecordBusyTimeTool::class)->definition();

    expect($tool->strict)->toBeTrue()
        ->and(SchemaBudget::of([$tool])->violations())->toBe([])
        ->and(app(TurnTools::class)->budget(AssistantMode::Tradesman)->violations())->toBe([]);
});

it('dvě různá obsazení v jedné odpovědi modelu se zapíšou obě', function () {
    $friday = Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30'], id: 'call_friday');
    $monday = Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-16', 'all_day' => true, 'from_time' => null, 'to_time' => null], id: 'call_monday');
    $model = TradesmanTurns::ask($this->scene, 'V pátek mám doktora a v pondělí jsem pryč.', [
        new Reply([...$friday->content, ...$monday->content], StopReason::ToolCall, $friday->usage),
        Reply::withText('Zapsala jsem pátek i pondělí.'),
    ]);

    expect(array_column(($this->rows)(), 'starts'))->toBe(['2026-11-13 09:00', '2026-11-16 00:00'])
        ->and(array_column(ReplyTurns::results($model), 0))->each->toStartWith('Obsazený čas je zapsaný.')
        ->and(CompanyActions::events($this->scene->company, 'calendar.busy_time_recorded'))->toHaveCount(2);
});

it('převod času drží pásmo firmy: dny o délce 23 a 25 hodin, konec 24:00, celý dnešek a hranice roku dopředu', function (string $now, array $input, array $hours) {
    TimeTravel::to($this, $now);

    ($this->say)($input);

    expect(($this->hours)())->toBe($hours);
})->with([
    'jarní den má 23 hodin' => ['2026-03-20 10:00', ['date' => '2026-03-29', 'all_day' => true, 'from_time' => null, 'to_time' => null], [23.0]],
    'podzimní den má 25 hodin' => ['2026-10-20 10:00', ['date' => '2026-10-25', 'all_day' => true, 'from_time' => null, 'to_time' => null], [25.0]],
    'konec 24:00 je půlnoc dalšího dne' => ['2026-11-09 10:00', ['from_time' => '22:00', 'to_time' => '24:00'], [2.0]],
    'celý dnešek, který už běží' => ['2026-11-09 10:00', ['date' => '2026-11-09', 'all_day' => true, 'from_time' => null, 'to_time' => null], [24.0]],
    'poslední den v roce dopředu' => ['2026-11-09 10:00', ['date' => '2027-11-10', 'all_day' => true, 'from_time' => null, 'to_time' => null], [24.0]],
    'dvojí hodina: začátek v prvním a konec v druhém výskytu blokuje delší úsek' => ['2026-10-20 10:00', ['date' => '2026-10-25', 'from_time' => '02:00', 'to_time' => '02:30'], [1.5]],
]);

it('den za hranicí roku dopředu a čas v neexistující hodině jarní změny se nezapíšou', function (string $now, array $input, string $text) {
    TimeTravel::to($this, $now);

    $model = ($this->say)($input);

    expect(($this->hours)())->toBe([])
        ->and(ReplyTurns::results($model)[0])->toBe([$text, true]);
})->with([
    'o den dál než rok' => ['2026-11-09 10:00', ['date' => '2027-11-11', 'all_day' => true, 'from_time' => null, 'to_time' => null], 'Obsazený čas se nezapsal. Obsazený čas je nejvýš 366 dní dopředu.'],
    'neexistující hodina' => ['2026-03-20 10:00', ['date' => '2026-03-29', 'from_time' => '02:00', 'to_time' => '02:30'], RecordBusyTimeTool::INVALID_TIMES],
]);
