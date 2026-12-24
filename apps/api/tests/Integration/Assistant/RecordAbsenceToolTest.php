<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\StopReason;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CalendarCollisions;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Calendar\Actions\RecordAbsence;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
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
 * Nepřítomnost z věty řemeslníka (#314). „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16, čas z kalendáře
 * nejdřív úterý 10. 11. 0:00. Nepřítomnost 11.–13. 11. má návrat v sobotu 14. 11. Důvod se nezná a nikam nedostane.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    $this->say = fn (array $input, string $said = 'Od středy do pátku jsem na dovolené.'): FakeModel => TradesmanTurns::ask($this->scene, $said, [
        Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-11-11', 'return_date' => '2026-11-14', ...$input]),
        Reply::withText('Zapsala jsem to.'),
    ]);

    $this->rows = fn (?Appointments $scene = null): array => CompanyContext::run(($scene ?? $this->scene)->company->id, fn () => DB::table('absences')
        ->selectRaw('state, version, membership_id, lower(during)::text as first_day, return_date::text as return_date')
        ->get()->map(fn (object $row) => (array) $row)->all());

    // Zákazník scény napíše novou zprávu a v tahu model zavolá `list_free_slots` na 10.–16. 11.; vrátí model tahu.
    $this->customerAsks = function (Appointments $scene, string $phone = '777123456'): FakeModel {
        Rooms::sms($scene->company, $phone, 'Máte příští týden čas?');
        $model = FakeModel::swap([
            Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-16'], id: 'call_slots'),
            Reply::withText('Předám to.'),
            ReplyTurns::forcedFails(),
        ]);
        $room = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
        Turns::run($scene->company, $room);

        return $model;
    };

    $this->windows = fn (FakeModel $model): array => array_map(
        fn (array $window) => substr($window['starts_at'], 5, 11).'-'.substr($window['ends_at'], 11, 5),
        json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body']['windows'],
    );
});

afterEach(fn () => Turns::repairInserts());

it('zapíše celé dny členství řemeslníka a Bára řekne, kdy je zpátky', function () {
    $model = ($this->say)([]);

    $membership = CompanyContext::run($this->scene->company->id, fn () => DB::table('memberships')->where('user_id', $this->scene->workerId)->value('id'));
    expect(($this->rows)())->toBe([['state' => 'active', 'version' => 1, 'membership_id' => $membership, 'first_day' => '2026-11-11', 'return_date' => '2026-11-14']])
        ->and(ReplyTurns::results($model))->toBe([[
            'Nepřítomnost je zapsaná. Do návratu 2026-11-14 se zákazníkům nenabízí žádný termín a nikdo neuvidí důvod. Řekni řemeslníkovi, co přesně jsi zapsala. Id záznamu pro případné zrušení (entry_id): '.CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->value('id')).'.',
            false,
        ]])
        ->and(CompanyActions::events($this->scene->company, 'calendar.absence_recorded'))->toHaveCount(1);
});

it('během nepřítomnosti zákazník dostane okna až od návratu', function () {
    $before = ($this->windows)(($this->customerAsks)($this->scene));
    ($this->say)([]);
    $after = ($this->windows)(($this->customerAsks)($this->scene));

    expect($before)->toBe(['11-10T08:00-16:00', '11-11T08:00-16:00', '11-12T08:00-16:00', '11-13T08:00-16:00', '11-16T08:00-16:00'])
        ->and($after)->toBe(['11-10T08:00-16:00', '11-16T08:00-16:00']);
});

it('opakované volání z téže zprávy nevytvoří duplicitu, jiná zpráva zapíše zvlášť', function () {
    $call = Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-11-11', 'return_date' => '2026-11-14']);
    $model = TradesmanTurns::ask($this->scene, 'Od středy do pátku jsem pryč.', [
        new Reply([...$call->content, ...$call->content], StopReason::ToolCall, $call->usage),
        Reply::withText('Zapsala jsem to.'),
    ]);

    expect(($this->rows)())->toHaveCount(1)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith('Nepřítomnost už je zapsaná, nic nového se nezapsalo.')
        ->and(CompanyActions::events($this->scene->company, 'calendar.absence_recorded'))->toHaveCount(1);

    ($this->say)([], 'Ještě jednou, ve středu až v pátek nejsem.');
    expect(($this->rows)())->toHaveCount(2);
});

it('neplatné dny se nezapíšou a výsledek vede Báru k opravě', function (array $input, string $text) {
    $model = ($this->say)($input);

    [$result, $error] = ReplyTurns::results($model)[0];
    expect(($this->rows)())->toBe([])
        ->and($error)->toBeTrue()
        ->and($result)->toContain($text);
})->with([
    'návrat před začátkem' => [['first_day' => '2026-11-13', 'return_date' => '2026-11-11'], 'po prvním dni'],
    'návrat v den začátku' => [['return_date' => '2026-11-11'], 'po prvním dni'],
    'den neexistuje' => [['first_day' => '2026-02-30'], RecordAbsenceTool::INVALID_DAYS],
    'den bez tvaru' => [['return_date' => 'v sobotu'], RecordAbsenceTool::INVALID_DAYS],
    'už skončila' => [['first_day' => '2026-11-02', 'return_date' => '2026-11-09'], 'už skončila'],
    'začíná příliš daleko' => [['first_day' => '2028-01-01', 'return_date' => '2028-01-05'], 'dní dopředu'],
    'trvá příliš dlouho' => [['first_day' => '2026-11-10', 'return_date' => '2028-01-01'], 'nejvýš 366 dní'],
]);

it('nepřítomnost, která už trvá, jde zapsat', function () {
    ($this->say)(['first_day' => '2026-11-07', 'return_date' => '2026-11-12']);

    expect(($this->rows)())->toHaveCount(1);
});

it('domluvený termín v dnech nepřítomnosti nepřesune ani nezruší a nástroj ho vrátí modelu', function () {
    $inside = $this->scene->agreed(Appointments::slot('2026-11-12 09:30'));
    $outside = $this->scene->agreed(Appointments::slot('2026-11-16 09:30'));
    Turns::drainEvents();

    $model = ($this->say)([]);

    [$text] = ReplyTurns::results($model)[0];
    expect($text)->toContain('už jsou tyto termíny:')
        ->toContain($inside)->toContain('2026-11-12T09:30:00+01:00')
        ->not->toContain($outside)
        ->and(($this->rows)())->toHaveCount(1)
        ->and($this->scene->load($inside)->state->value)->toBe('agreed')
        ->and($this->scene->load($outside)->state->value)->toBe('agreed');
});

it('zákaznický tah vidí jen chybějící okna, ne důvod, a nástroj zápisu nemá', function () {
    ($this->say)([], 'Od středy do pátku jsem na dovolené u moře kvůli rodině.');

    $model = ($this->customerAsks)($this->scene);
    $sent = json_encode(array_map(fn (Prompt $prompt) => [$prompt->system, $prompt->messages], $model->prompts()), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $tools = array_map(fn (TurnTool $tool) => $tool->name(), app(TurnTools::class)->forMode(AssistantMode::Customer));

    expect($sent)->not->toContain('dovolen')->not->toContain('u moře')->not->toContain('rodin')
        ->and(ReplyTurns::results($model)[0][0])->not->toContain('dovolen')
        ->and($tools)->not->toContain(RecordAbsenceTool::NAME)
        ->and(json_encode(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->get())))->not->toContain('dovolen');
});

it('cizí firma nepřítomnost nevidí a její okna se nezměnila', function () {
    $other = Appointments::scene(phone: '602999888');
    ($this->say)([]);

    expect(($this->rows)($other))->toBe([])
        ->and(($this->windows)(($this->customerAsks)($other, '602999888')))->toContain('11-11T08:00-16:00');
});

it('akce odmítne cizí aktér i zákazník a nic nezapíše', function (Closure $actor, string $code) {
    $result = CompanyActions::run($this->scene->company, new RecordAbsence($this->scene->workerId, LocalDate::fromString('2026-11-11'), LocalDate::fromString('2026-11-14')), actor: $actor($this->scene));

    expect($result->rejectionCode('unknown'))->toBe($code)
        ->and(($this->rows)())->toBe([]);
})->with([
    'jiný člen' => [fn (Appointments $scene) => Actor::tradesman($scene->company->id, (string) Str::uuid()), 'own_absence_only'],
    'zákazník' => [fn (Appointments $scene) => $scene->customer(), 'forbidden_for_customer'],
    'systém' => [fn (Appointments $scene) => $scene->system(), 'own_absence_only'],
]);

it('strict schéma nepřítomnosti se vejde bez neodhadovaných omezení a rozpočet režimu zůstane v mezích', function () {
    $tool = app(RecordAbsenceTool::class)->definition();

    expect($tool->strict)->toBeTrue()
        ->and(SchemaBudget::of([$tool])->violations())->toBe([])
        ->and(app(TurnTools::class)->budget(AssistantMode::Tradesman)->violations())->toBe([]);
});

it('dvě různé nepřítomnosti v jedné odpovědi modelu se zapíšou obě', function () {
    $first = Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-11-11', 'return_date' => '2026-11-12'], id: 'call_wednesday');
    $second = Reply::withToolCall(RecordAbsenceTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'first_day' => '2026-11-16', 'return_date' => '2026-11-18'], id: 'call_monday');
    $model = TradesmanTurns::ask($this->scene, 'Ve středu jsem pryč a pak v pondělí a v úterý.', [
        new Reply([...$first->content, ...$second->content], StopReason::ToolCall, $first->usage),
        Reply::withText('Zapsala jsem obě.'),
    ]);

    expect(array_column(($this->rows)(), 'first_day'))->toEqualCanonicalizing(['2026-11-11', '2026-11-16'])
        ->and(array_column(ReplyTurns::results($model), 0))->each->toStartWith('Nepřítomnost je zapsaná.')
        ->and(CompanyActions::events($this->scene->company, 'calendar.absence_recorded'))->toHaveCount(2);
});

it('kolize vypíše nejvýš strop nejbližších termínů a řekne celkový počet', function () {
    $count = 0;
    foreach (['2026-11-11', '2026-11-12', '2026-11-13'] as $day) {
        foreach (['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00'] as $time) {
            $this->scene->agreed(Appointments::slot("{$day} {$time}"));
            $count++;
        }
    }
    Turns::drainEvents();

    $model = ($this->say)([]);

    [$text] = ReplyTurns::results($model)[0];
    expect($count)->toBe(24)
        ->and(substr_count($text, '"appointment_id"'))->toBe(CalendarCollisions::MAX_LISTED)
        ->and($text)->toContain('Částí termínů je celkem 24, vidíš jen prvních 20 nejbližších')
        ->toContain('2026-11-11T08:00:00+01:00')
        ->not->toContain('2026-11-13T15:00:00+01:00');
});

it('kolize od dneška neobsahují termíny, které už skončily, ale ten, který právě běží, ano', function () {
    TimeTravel::to($this, '2026-11-09 07:00');
    $over = $this->scene->agreed(Appointments::slot('2026-11-09 08:00'));
    $running = $this->scene->agreed(Appointments::slot('2026-11-09 09:30'));
    $later = $this->scene->agreed(Appointments::slot('2026-11-09 13:00'));
    Turns::drainEvents();
    TimeTravel::to($this, '2026-11-09 10:00');

    $model = ($this->say)(['first_day' => '2026-11-09', 'return_date' => '2026-11-10']);

    [$text] = ReplyTurns::results($model)[0];
    expect($text)->toContain($running)->toContain($later)->not->toContain($over);
});
