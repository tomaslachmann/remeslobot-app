<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\Visits\VisitsTool;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\Blocks\Visits\VisitsBlock;
use App\Domain\People\Actions\NamePerson;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Čtecí nástroje režimu `tradesman` (#219: zítra, týden, volno, měsíc, „kdy jsem byl u…“): čtou
 * kalendář řemeslníka, se kterým parťák mluví, model dostane výsledek v obalu se zdrojem
 * a řemeslník blok v rozhovoru. Chyba (špatný den, kalendář bez zdrojů) je výsledek pro model,
 * ne blok.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

/** Zákazník se jménem a zakázkou u řemeslníka scény. */
function namedCustomer(Appointments $scene, string $name, string $phone, string $job = 'Koupelna', ?string $place = null): Appointments
{
    $person = People::create($scene->company, $name, $phone);

    return new Appointments($scene->company, $scene->workerId, $person, Jobs::create($scene->company, $person, $job, $place));
}

/**
 * Tah, ve kterém model zavolá `$tool` se vstupem `$input`; vrátí, co dostal model jako výsledek.
 *
 * @param  array<string, mixed>|Closure(Prompt): array<string, mixed>  $input  vstup volání, nebo odvozený z promptu (paměť nástrojů)
 * @return array{text: string, error: bool}
 */
function readTool(Appointments $scene, string $tool, array|Closure $input): array
{
    $call = fn (Prompt $prompt) => Reply::withToolCall($tool, $input instanceof Closure ? $input($prompt) : $input, id: 'call_read');
    $model = TradesmanTurns::ask($scene, 'Co mám v kalendáři?', [$call, Reply::withText('Tady to je.')]);
    $result = ReplyTurns::toolResult($model, 'call_read');

    $cut = strpos($result->content, "\n\nV tomto tahu");

    return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
}

/** Zákazník scény dostane tvary jména s krátkým jménem `$short`. */
function shortName(Appointments $scene, string $short): void
{
    People::run($scene->company, new NamePerson($scene->customerId, null, ['short_name' => $short, 'initial' => mb_substr($short, 0, 1), 'genitive' => $short, 'dative' => $short, 'accusative' => $short, 'instrumental' => $short]));
}

/** Jedna část termínu v bloku (bez ID). */
function part(string $start, string $end, string $state, ?string $customer, string $job = 'Koupelna'): array
{
    return ['start' => $start, 'end' => $end, 'kind' => 'survey', 'state' => $state, 'customer' => $customer, 'job' => $job];
}

/** @return list<array<string, mixed>> části termínů posledního bloku bez ID termínů a zákazníka (ta má vlastní test) */
function blockParts(Appointments $scene, string $field = 'appointments'): array
{
    return array_map(fn (array $part) => array_diff_key($part, ['appointment_id' => true, 'person_id' => true]), TradesmanTurns::lastBlock($scene)['slots'][$field]);
}

it('get_day_schedule: termíny řemeslníka v den, čekající i domluvené, v pořadí, se zákazníkem a zakázkou', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->held($jana->tradesman(), Appointments::slot('2026-11-10 13:00'));
    $jana->agreed(Appointments::slot('2026-11-10 08:00'));
    // Jiný den a uvolněný termín v bloku nejsou.
    $jana->agreed(Appointments::slot('2026-11-11 08:00'));
    $jana->release($jana->tradesman(), $jana->held($jana->tradesman(), Appointments::slot('2026-11-10 15:00')));

    $result = readTool($scene, DayScheduleTool::NAME, ['date' => '2026-11-10']);

    expect(TradesmanTurns::lastBlock($scene))->type->toBe('schedule_day')
        ->and(TradesmanTurns::lastBlock($scene)['slots']['date'])->toBe('2026-11-10')
        // Mezery dne (#602): okna pracovní doby 8–16 mezi termíny, s tím, jakou část dne zabírají.
        ->and(TradesmanTurns::lastBlock($scene)['slots']['free'])->toEqual([
            ['start' => '2026-11-10T09:00:00+01:00', 'end' => '2026-11-10T13:00:00+01:00', 'extent' => 'part'],
            ['start' => '2026-11-10T14:00:00+01:00', 'end' => '2026-11-10T16:00:00+01:00', 'extent' => 'until_end'],
        ])
        ->and(blockParts($scene))->toEqual([
            part('2026-11-10T08:00:00+01:00', '2026-11-10T09:00:00+01:00', 'agreed', 'Jana Nováková'),
            part('2026-11-10T13:00:00+01:00', '2026-11-10T14:00:00+01:00', 'awaiting_customer', 'Jana Nováková'),
        ])
        ->and(json_decode($result['text'], true)['source'])->toBe(DayScheduleTool::NAME);
});

it('get_week_schedule: týden od pondělí do neděle kolem zadaného dne', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-11-13 08:00'));
    $jana->agreed(Appointments::slot('2026-11-17 08:00'));

    readTool($scene, WeekScheduleTool::NAME, ['date' => '2026-11-11']);

    expect(TradesmanTurns::lastBlock($scene)['type'])->toBe('schedule_week')
        ->and(array_diff_key(TradesmanTurns::lastBlock($scene)['slots'], ['appointments' => true]))->toEqual(['from' => '2026-11-09', 'to' => '2026-11-15'])
        ->and(blockParts($scene))->toEqual([part('2026-11-13T08:00:00+01:00', '2026-11-13T09:00:00+01:00', 'agreed', 'Jana Nováková')]);
});

it('get_month_schedule: termíny celého měsíce; měsíc mimo tvar je chyba pro model, ne blok', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-11-30 08:00'));
    $jana->agreed(Appointments::slot('2026-12-01 08:00'));

    readTool($scene, MonthScheduleTool::NAME, ['month' => '2026-11']);

    expect(TradesmanTurns::lastBlock($scene))->toMatchArray(['type' => 'schedule_month'])
        ->and(TradesmanTurns::lastBlock($scene)['slots']['month'])->toBe('2026-11')
        ->and(blockParts($scene))->toEqual([part('2026-11-30T08:00:00+01:00', '2026-11-30T09:00:00+01:00', 'agreed', 'Jana Nováková')]);

    $wrong = readTool($scene, MonthScheduleTool::NAME, ['month' => '2026-13']);

    expect($wrong['error'])->toBeTrue()
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'block', 'text_assistant', 'text_user', 'text_assistant']);
});

it('list_visits: domluvené návštěvy u zákazníka, které už proběhly, od nejnovější', function () {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at('2026-10-01 10:00'));
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-10-05 08:00'));
    $jana->agreed(Appointments::slot('2026-10-20 08:00'));
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Budoucí termín ani čekající podržení návštěvou nejsou.
    $jana->agreed(Appointments::slot('2026-11-12 08:00'));

    readTool($scene, VisitsTool::NAME, ['name' => 'Nováková']);

    expect(TradesmanTurns::lastBlock($scene))->type->toBe('visits')
        ->and(TradesmanTurns::lastBlock($scene)['slots']['customer'])->toBe('Jana Nováková')
        ->and(blockParts($scene, 'visits'))->toEqual([
            part('2026-10-20T08:00:00+02:00', '2026-10-20T09:00:00+02:00', 'agreed', 'Jana Nováková'),
            part('2026-10-05T08:00:00+02:00', '2026-10-05T09:00:00+02:00', 'agreed', 'Jana Nováková'),
        ]);
});

it('list_visits: člověka najde i podle krátkého jména od řemeslníka', function () {
    $scene = Appointments::scene();
    shortName(namedCustomer($scene, 'Josef Malý', '+420777555444'), 'Pepa');

    readTool($scene, VisitsTool::NAME, ['name' => 'Pepa']);

    expect(TradesmanTurns::lastBlock($scene)['slots'])->toMatchArray(['customer' => 'Josef Malý', 'customer_short' => 'Pepa']);
});

it('list_visits: víc lidí se jménem dá modelu kandidáty bez bloku, person_id pak blok; nikdo nic', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    namedCustomer($scene, 'Eva Nováková', '+420777555333');

    // Paměť nástrojů přehraje tahy, které začaly dřív: zprávy jdou po minutě, kandidáti jsou poslední výsledek před výběrem.
    TimeTravel::to($this, '2026-11-09 10:00');
    $nobody = readTool($scene, VisitsTool::NAME, ['name' => 'Dvořák']);
    TimeTravel::to($this, '2026-11-09 10:01');
    $candidates = readTool($scene, VisitsTool::NAME, ['name' => 'Nováková']);

    expect(json_decode($candidates['text'], true)['body']['candidates'])->toHaveCount(2)
        ->and($nobody['error'])->toBeFalse()
        ->and($nobody['text'])->toBe('Nikoho takového mezi lidmi firmy nemáš. Zeptej se řemeslníka, jak se zákazník jmenuje.')
        ->and(TradesmanTurns::lastBlock($scene))->toBeNull();

    TimeTravel::to($this, '2026-11-09 10:02');
    // Odvozený fake: `person_id` Jany vezme z kandidátů v bloku paměti nástrojů.
    readTool($scene, VisitsTool::NAME, function (Prompt $prompt): array {
        $candidates = json_decode(explode("\n\n", ToolMemories::remembered($prompt, VisitsTool::NAME)['result'])[0], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];

        return ['name' => 'Nováková', 'person_id' => array_column($candidates, 'person_id', 'name')['Jana Nováková'] ?? 'chybi'];
    });

    expect(TradesmanTurns::lastBlock($scene)['slots'])->toEqual(['customer' => 'Jana Nováková', 'person_id' => $jana->customerId, 'total' => 0, 'visits' => []]);
});

it('blok nese, čí termín je a kde: ID zákazníka, iniciálu a místo realizace, když je má; model je nedostane (#602)', function (string $tool, array $input, string $type, string $field) {
    $scene = Appointments::scene();
    $marie = namedCustomer($scene, 'Ing. Marie Horáková', '+420777555444', place: 'Na Výšinách 12, Praha 6');
    shortName($marie, 'Horáková');
    $jan = namedCustomer($scene, 'Jan Kos', '+420777555333');
    appointmentFor($marie, $tool);
    $jan->agreed(Appointments::slot('2026-11-10 12:00'));

    $body = json_decode(readTool($scene, $tool, $input)['text'], true)['body'];
    $block = TradesmanTurns::lastBlock($scene);
    $ofMarie = $block['slots'][$field][0];

    expect(array_intersect_key($ofMarie, ['person_id' => true, 'initial' => true, 'place' => true]))->toEqual(['person_id' => $marie->customerId, 'initial' => 'H', 'place' => 'Na Výšinách 12, Praha 6'])
        ->and($body[$field][0])->not->toHaveKeys(['person_id', 'initial', 'place']);
    if ($field === 'appointments') {
        // Člověk bez iniciály a zakázka bez místa je v bloku nemají vůbec.
        expect($block['slots'][$field][1])->toMatchArray(['person_id' => $jan->customerId])->not->toHaveKeys(['initial', 'place']);
    }
    app(BlockTypes::class)->validate($type, $block['slots']);
})->with('kalendář a návštěvy');

it('list_visits: blok říká, kolik návštěv je celkem, i když jich nese jen strop, a nese ID a iniciálu zákazníka (#602)', function () {
    $scene = Appointments::scene();
    $marie = customerWithOptionalShortName($scene, 'Horáková');
    $this->travelTo(Appointments::at('2026-09-01 10:00'));
    foreach (range(1, VisitsTool::VISITS + 2) as $day) {
        $marie->agreed(Appointments::slot(sprintf('2026-09-%02d 08:00', $day + 1)));
    }
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Budoucí termín se nepočítá.
    $marie->agreed(Appointments::slot('2026-11-12 08:00'));

    $body = json_decode(readTool($scene, VisitsTool::NAME, ['name' => 'Horáková'])['text'], true)['body'];
    $slots = TradesmanTurns::lastBlock($scene)['slots'];

    expect($slots['visits'])->toHaveCount(VisitsTool::VISITS)
        ->and(array_intersect_key($slots, ['total' => true, 'person_id' => true, 'initial' => true]))->toEqual(['total' => VisitsTool::VISITS + 2, 'person_id' => $marie->customerId, 'initial' => 'H'])
        ->and($body)->not->toHaveKeys(['total', 'person_id', 'initial']);
    app(BlockTypes::class)->validate(VisitsBlock::NAME, $slots);
});

it('get_day_schedule: mezery nemá den, který už skončil, ani kalendář s neznámým zdrojem; firma bez pracovní doby taky ne', function () {
    $scene = Appointments::scene();
    // Termín se domlouvá před svým časem (čas, který už začal, se nenabízí, #1920); den skončil až potom.
    $this->travelTo(Appointments::at('2026-11-05 10:00'));
    $scene->agreed(Appointments::slot('2026-11-06 09:00'));
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    readTool($scene, DayScheduleTool::NAME, ['date' => '2026-11-06']);
    expect(TradesmanTurns::lastBlock($scene)['slots']['free'])->toEqual([]);

    // Dnešek od teď (10:00), ne od rána.
    readTool($scene, DayScheduleTool::NAME, ['date' => '2026-11-09']);
    expect(TradesmanTurns::lastBlock($scene)['slots']['free'])->toEqual([['start' => '2026-11-09T10:00:00+01:00', 'end' => '2026-11-09T16:00:00+01:00', 'extent' => 'until_end']]);

    app()->offsetUnset(BusyTimeSource::class);
    readTool($scene, DayScheduleTool::NAME, ['date' => '2026-11-10']);
    expect(TradesmanTurns::lastBlock($scene)['slots']['free'])->toEqual([]);
    app(BlockTypes::class)->validate('schedule_day', TradesmanTurns::lastBlock($scene)['slots']);
});

it('get_free_time: blok nese termíny těch dnů a u okna, jakou část pracovního dne zabírá; model ne (#602)', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->held($jana->tradesman(), Appointments::slot('2026-11-10 08:00'));

    $body = json_decode(readTool($scene, FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-11'])['text'], true)['body'];
    $slots = TradesmanTurns::lastBlock($scene)['slots'];

    expect($slots['windows'])->toEqual([
        ['start' => '2026-11-10T09:00:00+01:00', 'end' => '2026-11-10T16:00:00+01:00', 'extent' => 'until_end'],
        ['start' => '2026-11-11T08:00:00+01:00', 'end' => '2026-11-11T16:00:00+01:00', 'extent' => 'whole_day'],
    ])
        ->and(blockParts($scene))->toEqual([part('2026-11-10T08:00:00+01:00', '2026-11-10T09:00:00+01:00', 'awaiting_customer', 'Jana Nováková')])
        ->and($body)->not->toHaveKey('appointments')
        ->and($body['windows'][0])->not->toHaveKey('extent');
    app(BlockTypes::class)->validate('free_time', $slots);
});

dataset('kalendář a návštěvy', [
    'den' => [DayScheduleTool::NAME, ['date' => '2026-11-10'], 'schedule_day', 'appointments'],
    'týden' => [WeekScheduleTool::NAME, ['date' => '2026-11-10'], 'schedule_week', 'appointments'],
    'měsíc' => [MonthScheduleTool::NAME, ['month' => '2026-11'], 'schedule_month', 'appointments'],
    'návštěvy' => [VisitsTool::NAME, ['name' => 'Horáková'], 'visits', 'visits'],
]);

/** Termín zákazníka: 10. 11. v kalendáři, nebo když je `$tool` návštěvy, už proběhlý. */
function appointmentFor(Appointments $customer, string $tool): void
{
    if ($tool === VisitsTool::NAME) {
        test()->travelTo(Appointments::at('2026-11-02 10:00'));
        $customer->agreed(Appointments::slot('2026-11-03 08:00'));
        test()->travelTo(Appointments::at('2026-11-09 10:00'));

        return;
    }
    $customer->agreed(Appointments::slot('2026-11-10 08:00'));
}

dataset('krátké jméno', [
    's krátkým jménem' => ['Horáková'],
    'bez krátkého jména' => [null],
]);

/** Zákaznice Marie Horáková; s `$short` má i tvary jména. */
function customerWithOptionalShortName(Appointments $scene, ?string $short): Appointments
{
    $customer = namedCustomer($scene, 'Ing. Marie Horáková', '+420777555444');
    if ($short !== null) {
        shortName($customer, $short);
    }

    return $customer;
}

it('blok nese celé jméno a krátké, když je; model dostane celé a krátké nevidí', function (string $tool, array $input, string $type, string $field, ?string $short) {
    $scene = Appointments::scene();
    appointmentFor(customerWithOptionalShortName($scene, $short), $tool);

    $body = json_decode(readTool($scene, $tool, $input)['text'], true)['body'];
    $block = TradesmanTurns::lastBlock($scene);

    expect(array_column($block['slots'][$field], 'customer'))->toBe(['Ing. Marie Horáková'])
        ->and($block['slots'][$field][0]['customer_short'] ?? null)->toBe($short)
        ->and(array_key_exists('customer_short', $block['slots'][$field][0]))->toBe($short !== null)
        ->and(array_column($body[$field], 'customer'))->toBe(['Ing. Marie Horáková'])
        ->and($body[$field][0])->not->toHaveKey('customer_short');
    app(BlockTypes::class)->validate($type, $block['slots']);
})->with('kalendář a návštěvy')->with('krátké jméno');

it('list_visits: horní zákazník v bloku nese celé jméno a krátké, když je; model dostane jen celé', function (?string $short) {
    $scene = Appointments::scene();
    customerWithOptionalShortName($scene, $short);

    $body = json_decode(readTool($scene, VisitsTool::NAME, ['name' => 'Horáková'])['text'], true)['body'];
    $slots = TradesmanTurns::lastBlock($scene)['slots'];

    expect($slots['customer'])->toBe('Ing. Marie Horáková')
        ->and($slots['customer_short'] ?? null)->toBe($short)
        ->and(array_key_exists('customer_short', $slots))->toBe($short !== null)
        ->and($body['customer'])->toBe('Ing. Marie Horáková')
        ->and($body)->not->toHaveKey('customer_short');
    app(BlockTypes::class)->validate(VisitsBlock::NAME, $slots);
})->with('krátké jméno');

it('zákazník bez jména zůstane v bloku i pro model null a krátké jméno nemá', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-10 08:00'));

    $body = json_decode(readTool($scene, DayScheduleTool::NAME, ['date' => '2026-11-10'])['text'], true)['body'];
    $block = TradesmanTurns::lastBlock($scene);

    expect(array_column($block['slots']['appointments'], 'customer'))->toBe([null])
        ->and($block['slots']['appointments'][0])->not->toHaveKey('customer_short')
        ->and(array_column($body['appointments'], 'customer'))->toBe([null]);
    app(BlockTypes::class)->validate('schedule_day', $block['slots']);
});

it('blok bez krátkého jména z doby před změnou i blok s krátkým jménem projdou, jiné pole navíc ne', function () {
    $part = ['appointment_id' => 'a', 'start' => 's', 'end' => 'e', 'kind' => 'survey', 'state' => 'agreed', 'customer' => 'Marie Horáková', 'job' => 'Koupelna'];
    $types = app(BlockTypes::class);

    $types->validate('schedule_day', ['date' => '2026-11-10', 'appointments' => [$part]]);
    $types->validate('schedule_day', ['date' => '2026-11-10', 'appointments' => [[...$part, 'customer_short' => 'Horáková']]]);
    $types->validate('visits', ['customer' => 'Marie Horáková', 'customer_short' => 'Horáková', 'visits' => []]);

    expect(fn () => $types->validate('schedule_day', ['date' => '2026-11-10', 'appointments' => [[...$part, 'nickname' => 'Máňa']]]))->toThrow(Rejection::class);
});

it('get_free_time: rozsah delší než 31 dní, obrácený nebo jen v minulosti je chyba pro model', function (array $input) {
    $scene = Appointments::scene();

    expect(readTool($scene, FreeTimeTool::NAME, $input)['error'])->toBeTrue()
        ->and(TradesmanTurns::lastBlock($scene))->toBeNull();
})->with([
    'víc než 31 dní' => [['from' => '2026-11-09', 'to' => '2026-12-10']],
    'obrácený' => [['from' => '2026-11-12', 'to' => '2026-11-10']],
    'minulost' => [['from' => '2026-11-02', 'to' => '2026-11-08']],
    'den mimo kalendář' => [['from' => '2026-11-31', 'to' => '2026-12-01']],
]);

it('get_free_time: dlouhý rozsah i den mimo kalendář mají pro model stejný text jako dřív', function (array $input, string $text) {
    expect(readTool(Appointments::scene(), FreeTimeTool::NAME, $input)['text'])->toStartWith($text);
})->with([
    'víc než 31 dní' => [['from' => '2026-11-09', 'to' => '2026-12-10'], 'Volno hledám ve dnech od–do, nejvýš 31 dní. Zkus kratší rozsah.'],
    'den mimo kalendář' => [['from' => '2026-11-31', 'to' => '2026-12-01'], 'Takový den v kalendáři není. Pošli den jako YYYY-MM-DD.'],
]);

it('get_free_time: firma bez pracovní doby je chyba pro model, ne blok', function () {
    $company = Companies::create('Hájek podlahy');
    $worker = Companies::user();
    Companies::addMember($company, $worker);
    // Řemeslník bez zákazníka a zakázky: jde jen o kalendář firmy.
    $scene = new Appointments($company, $worker->id, '', '');

    $result = readTool($scene, FreeTimeTool::NAME, ['from' => '2026-11-10', 'to' => '2026-11-10']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toContain('pracovní dobu')
        ->and(TradesmanTurns::lastBlock($scene))->toBeNull();
});

/** Dny v týdnu částí termínů (`weekday`) v tom, co dostal model, v pořadí částí. */
function modelWeekdays(Appointments $scene, string $tool, array $input, string $field = 'appointments'): array
{
    return array_map(fn (array $part) => substr($part['start'], 0, 10).' '.$part['weekday'], json_decode(readTool($scene, $tool, $input)['text'], true)['body'][$field]);
}

it('model dostane u každého termínu den v týdnu; blok ho nemá', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-11-13 08:00'));
    $jana->agreed(Appointments::slot('2026-11-15 08:00'));

    expect(modelWeekdays($scene, WeekScheduleTool::NAME, ['date' => '2026-11-11']))->toBe(['2026-11-13 pátek', '2026-11-15 neděle'])
        ->and(TradesmanTurns::lastBlock($scene)['slots']['appointments'][0])->not->toHaveKey('weekday');
    app(BlockTypes::class)->validate('schedule_week', TradesmanTurns::lastBlock($scene)['slots']);
});

it('den v týdnu sedí přes přelom měsíce i roku', function () {
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-11-30 08:00'));
    $jana->agreed(Appointments::slot('2026-12-01 08:00'));
    $jana->agreed(Appointments::slot('2026-12-31 08:00'));
    $jana->agreed(Appointments::slot('2027-01-01 08:00'));

    expect(modelWeekdays($scene, WeekScheduleTool::NAME, ['date' => '2026-11-30']))->toBe(['2026-11-30 pondělí', '2026-12-01 úterý'])
        ->and(modelWeekdays($scene, WeekScheduleTool::NAME, ['date' => '2026-12-31']))->toBe(['2026-12-31 čtvrtek', '2027-01-01 pátek']);
});

it('den v týdnu sedí přes změnu času (podle místního dne, ne UTC)', function () {
    $this->travelTo(Appointments::at('2026-10-19 10:00'));
    $scene = Appointments::scene();
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    // Sobota v letním čase (+02:00), neděle, kdy se čas vrací (+01:00), a pondělí po ní.
    $jana->agreed(Appointments::slot('2026-10-24 00:30'));
    $jana->agreed(Appointments::slot('2026-10-25 00:30'));
    $jana->agreed(Appointments::slot('2026-10-26 00:30'));

    expect(modelWeekdays($scene, WeekScheduleTool::NAME, ['date' => '2026-10-21']))->toBe(['2026-10-24 sobota', '2026-10-25 neděle'])
        ->and(modelWeekdays($scene, DayScheduleTool::NAME, ['date' => '2026-10-26']))->toBe(['2026-10-26 pondělí']);
});

it('den v týdnu mají i měsíc, návštěvy a volná okna pro model', function () {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at('2026-10-01 10:00'));
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $jana->agreed(Appointments::slot('2026-10-05 08:00'));
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $jana->agreed(Appointments::slot('2026-11-30 08:00'));
    $jana->agreed(Appointments::slot('2026-11-12 09:00'));

    $free = json_decode(readTool($scene, FreeTimeTool::NAME, ['from' => '2026-11-12', 'to' => '2026-11-13'])['text'], true)['body']['windows'];

    expect(modelWeekdays($scene, MonthScheduleTool::NAME, ['month' => '2026-11']))->toBe(['2026-11-12 čtvrtek', '2026-11-30 pondělí'])
        ->and(modelWeekdays($scene, VisitsTool::NAME, ['name' => 'Nováková'], 'visits'))->toBe(['2026-10-05 pondělí'])
        ->and(array_map(fn (array $window) => substr($window['start'], 0, 10).' '.$window['weekday'], $free))->toBe(['2026-11-12 čtvrtek', '2026-11-12 čtvrtek', '2026-11-13 pátek']);
});

it('kalendář kolegy v bloku není: den, týden, měsíc ani návštěvy', function (string $tool, array $input, string $field) {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at('2026-11-02 10:00'));
    $jana = namedCustomer($scene, 'Jana Nováková', '+420777555444');
    $colleague = Appointments::scene($scene->company, '602999888');
    // Kolega byl u téže zákaznice a má termín ve stejný den jako řemeslník.
    (new Appointments($scene->company, $colleague->workerId, $jana->customerId, $jana->jobId))->agreed(Appointments::slot('2026-11-03 08:00'));
    $colleague->agreed(Appointments::slot('2026-11-10 12:00'));
    $jana->agreed(Appointments::slot('2026-11-10 08:00'));
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    readTool($scene, $tool, $input);

    expect(array_column(TradesmanTurns::lastBlock($scene)['slots'][$field], 'start'))->toBe($field === 'visits' ? [] : ['2026-11-10T08:00:00+01:00']);
})->with([
    'den' => [DayScheduleTool::NAME, ['date' => '2026-11-10'], 'appointments'],
    'týden' => [WeekScheduleTool::NAME, ['date' => '2026-11-10'], 'appointments'],
    'měsíc' => [MonthScheduleTool::NAME, ['month' => '2026-11'], 'appointments'],
    'návštěvy' => [VisitsTool::NAME, ['name' => 'Jana Nováková'], 'visits'],
]);

it('na kalendář se ptá člen, který není nejstarší vlastník: dostane svůj kalendář, ne vlastníka (#1171)', function (string $tool, array $input) {
    $owner = Appointments::scene();
    $member = Companies::user();
    Companies::addMember($owner->company, $member, 'member');
    $ofMember = new Appointments($owner->company, $member->id, $owner->customerId, $owner->jobId);
    $owner->agreed(Appointments::slot('2026-11-10 08:00'));
    $ofMember->agreed(Appointments::slot('2026-11-10 12:00'));

    readTool($ofMember, $tool, $input);

    expect(array_column(TradesmanTurns::lastBlock($ofMember)['slots']['appointments'], 'start'))->toBe(['2026-11-10T12:00:00+01:00'])
        ->and(TradesmanTurns::lastBlock($owner))->toBeNull();
})->with([
    'den' => [DayScheduleTool::NAME, ['date' => '2026-11-10']],
    'týden' => [WeekScheduleTool::NAME, ['date' => '2026-11-10']],
]);
