<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;

/*
 * Výtah historie nese obsah bloků a větu před nástrojem (#806, rozbor v #802): Bára ví, co
 * řemeslníkovi ukázala, jako kolegyně, která si pamatuje, co před chvílí řekla. Výtah má strop
 * a nese jen data bloku. Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** @return array<string, mixed> část termínu, jak ji má blok, se vším, co výtah nenese */
function shownPart(int $index, string $job = 'Výměna bojleru', string $customer = 'Jana Nováková'): array
{
    return [
        'appointment_id' => (string) Str::uuid7(),
        'start' => sprintf('2026-11-10T%02d:00:00+01:00', 6 + $index % 12),
        'end' => sprintf('2026-11-10T%02d:30:00+01:00', 6 + $index % 12),
        'kind' => 'survey',
        'state' => 'agreed',
        'customer' => $customer,
        'customer_short' => 'Jana',
        'job' => $job,
    ];
}

/** @return array<string, mixed> část termínu ve výtahu */
function briefPart(int $index): array
{
    return array_diff_key(shownPart($index), ['appointment_id' => true, 'customer_short' => true]);
}

/** @return array<string, mixed> část termínu ve výtahu seznamu ukázaného v pořadí; všechny části jsou 10. 11., v úterý */
function orderedBriefPart(int $index): array
{
    return ['n' => $index + 1, 'day' => 'úterý', ...briefPart($index)];
}

/** @return list<array<string, mixed>> */
function shownParts(int $count): array
{
    return array_map(fn (int $index) => shownPart($index), range(0, $count - 1));
}

/**
 * Zapíše obsah záznamu parťáka a vrátí výtah poslední položky historie.
 *
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function shownBrief(Appointments $scene, string $kind, array $body): array
{
    Appointments::ok(Conversations::append($scene->assistantFor(), $scene->workerId, $kind, $body));
    $history = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));

    return $history[array_key_last($history)];
}

/** @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> druh bloku, jeho sloty a očekávaný výtah */
function blockBriefCases(): array
{
    return [
        'den' => ['schedule_day', ['date' => '2026-11-10', 'appointments' => shownParts(2)], ['date' => '2026-11-10', 'appointments' => [orderedBriefPart(0), orderedBriefPart(1)]]],
        // Týden: tři termíny jednoho dne jsou na obrazovce jeden řádek, proto všechny n 1.
        'týden' => ['schedule_week', ['from' => '2026-11-09', 'to' => '2026-11-15', 'appointments' => shownParts(3)], ['from' => '2026-11-09', 'to' => '2026-11-15', 'appointments' => array_map(fn (int $index) => [...orderedBriefPart($index), 'n' => 1], range(0, 2))]],
        // Měsíc je mřížka dnů, položky v pořadí řemeslník nevidí: ani pořadí, ani den.
        'měsíc' => ['schedule_month', ['month' => '2026-11', 'appointments' => shownParts(1)], ['month' => '2026-11', 'appointments' => [briefPart(0)]]],
        'návštěvy' => ['visits', ['customer' => 'Jana Nováková', 'customer_short' => 'Jana', 'visits' => shownParts(1)], ['customer' => 'Jana Nováková', 'visits' => [orderedBriefPart(0)]]],
        'předávací protokol' => ['handover_protocol', ['protocol_id' => '01890000-0000-7000-8000-000000000001', 'job' => 'Koupelna'], ['job' => 'Koupelna']],
        'dokument' => ['paper', ['paper_id' => '01890000-0000-7000-8000-000000000002', 'title' => 'Záruční list'], ['title' => 'Záruční list']],
        'volno' => [
            'free_time',
            ['from' => '2026-11-10', 'to' => '2026-11-10', 'windows' => [['start' => '2026-11-10T08:00:00+01:00', 'end' => '2026-11-10T09:00:00+01:00']], 'unknown' => ['busy_time']],
            ['from' => '2026-11-10', 'to' => '2026-11-10', 'unknown' => ['busy_time'], 'windows' => [['n' => 1, 'day' => 'úterý', 'start' => '2026-11-10T08:00:00+01:00', 'end' => '2026-11-10T09:00:00+01:00']]],
        ],
        // Týdenní shrnutí: věta, o kom a adresa, aby šlo „to s tím psem“ zapomenout; u dohody věta a pro koho; původ, ID a čas ne.
        'nabídka dvojic jméno a hlas' => [
            'assistant_pairs',
            ['pairs' => [['key' => 'tomas', 'name' => 'Tomáš', 'gender' => 'male', 'voice' => 'mužský hlas', 'description' => 'klidný, hluboký', 'sample_url' => null], ['key' => 'eva', 'name' => 'Eva', 'gender' => 'female', 'voice' => 'ženský hlas', 'description' => 'rázná, rychlá', 'sample_url' => null]]],
            ['pairs' => ['tomas', 'eva']],
        ],
        // Týdenní shrnutí: věta, o kom a adresa, aby šlo „to s tím psem“ zapomenout; u dohody věta
        'co se naučila' => [
            'learned_week',
            ['memories' => [['address' => 'memories/0192f0c1-7a3e-7000-8000-000000000001', 'text' => 'Zvonit dvakrát, mají psa.', 'about' => 'Jana Nováková', 'origin' => 'said', 'remembered_at' => '2026-11-09T09:00:00+01:00']],
                'agreements' => [['id' => '0192f0c1-7a3e-7000-8000-000000000002', 'sentence' => 'S Janou Novákovou si tykáme.', 'scope' => 'Jana Nováková', 'agreed_at' => '2026-11-10T09:00:00+01:00']]],
            ['memories' => [['address' => 'memories/0192f0c1-7a3e-7000-8000-000000000001', 'text' => 'Zvonit dvakrát, mají psa.', 'about' => 'Jana Nováková']],
                'agreements' => [['sentence' => 'S Janou Novákovou si tykáme.', 'scope' => 'Jana Nováková']]],
        ],
    ];
}

dataset('druhy bloků', fn () => blockBriefCases());

it('v dalším tahu Bára ví, co ukázala: ten třetí termín a větu před nástrojem', function () {
    $scene = Appointments::scene();
    foreach (['08:00', '10:00', '13:00', '15:00'] as $start) {
        $scene->agreed(Appointments::slot("2026-11-10 {$start}"));
    }
    TradesmanTurns::ask($scene, 'Co mám zítra?', [
        Reply::withToolCall(DayScheduleTool::NAME, ['date' => '2026-11-10'], text: 'Kouknu ti do kalendáře.'),
        Reply::withText('Zítra máš čtyři termíny.'),
    ]);

    $model = TradesmanTurns::ask($scene, 'A ten třetí je kdy?', [
        Reply::withToolCall(DayScheduleTool::NAME, ['date' => '2026-11-10']),
        Reply::withText('Pořád ve 13 hodin.'),
    ]);
    [, $block, $answer] = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];

    expect($block['block']['type'])->toBe('schedule_day')
        ->and($block['block']['slots']['date'])->toBe('2026-11-10')
        ->and(array_column($block['block']['slots']['appointments'], 'start'))->toBe([
            '2026-11-10T08:00:00+01:00', '2026-11-10T10:00:00+01:00', '2026-11-10T13:00:00+01:00', '2026-11-10T15:00:00+01:00',
        ])
        ->and($block['block']['slots']['appointments'][2])->not->toHaveKey('appointment_id')
        ->and($block['block']['slots']['appointments'][2])->toMatchArray(['n' => 3, 'day' => 'úterý'])
        ->and($answer)->toMatchArray(['thinking' => 'Kouknu ti do kalendáře.', 'text' => 'Zítra máš čtyři termíny.']);
});

it('výtah nese jen data bloku, bez ID a krátkého jména', function (string $type, array $slots, array $brief) {
    expect(shownBrief(Appointments::scene(), 'block', ['type' => $type, 'slots' => $slots])['block'])->toEqual(['type' => $type, 'slots' => $brief]);
})->with('druhy bloků');

it('každý druh bloku z registru má případ výtahu', function () {
    $names = array_map(fn ($module) => $module->name(), app(BlockTypes::class)->all());
    $cases = array_column(blockBriefCases(), 0);
    sort($names);
    sort($cases);

    expect($names)->not->toBeEmpty()->and($names)->toBe($cases);
});

it('strop: nejvýš deset položek v pořadí bloku, kolik se nevešlo a texty do 80 znaků', function () {
    $long = str_repeat('Š', 300);
    $parts = array_map(fn (int $index) => shownPart($index, $long, $long), range(0, 29));

    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'schedule_month', 'slots' => ['month' => '2026-11', 'appointments' => $parts]])['block']['slots'];

    expect($brief['appointments'])->toHaveCount(10)
        ->and(array_column($brief['appointments'], 'start'))->toBe(array_column(array_slice($parts, 0, 10), 'start'))
        ->and($brief['omitted'])->toBe(20)
        ->and(mb_strlen($brief['appointments'][0]['job']))->toBe(80)
        ->and(mb_strlen($brief['appointments'][0]['customer']))->toBe(80)
        ->and(strlen(json_encode($brief, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))->toBeLessThan(5000);
});

it('co se naučila: strop platí zvlášť pro paměti i dohody a zbytek se sečte', function () {
    $memories = array_map(fn (int $i): array => ['address' => "memories/{$i}", 'text' => "Paměť {$i}.", 'about' => null], range(1, 12));
    $agreements = array_map(fn (int $i): array => ['id' => "id-{$i}", 'sentence' => "Dohoda {$i}.", 'scope' => 'Firma', 'agreed_at' => '2026-11-10T09:00:00+01:00'], range(1, 13));

    $brief = app(BlockTypes::class)->brief(new Block('learned_week', ['memories' => $memories, 'agreements' => $agreements]))->body()['slots'];

    expect($brief['memories'])->toHaveCount(10)
        ->and($brief['agreements'])->toHaveCount(10)
        ->and($brief['omitted'])->toBe(5);
});

it('seznam, který se vejde, nepřidá údaj o zbytku', function () {
    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'schedule_day', 'slots' => ['date' => '2026-11-10', 'appointments' => shownParts(10)]])['block']['slots'];

    expect($brief['appointments'])->toHaveCount(10)
        ->and($brief)->not->toHaveKey('omitted');
});

it('ten třetí: položka seznamu nese pořadí od 1 a den v týdnu, v pořadí bloku', function () {
    $days = ['2026-11-09', '2026-11-10', '2026-11-12', '2026-11-13', '2026-11-14', '2026-11-15'];
    $windows = array_map(fn (string $day) => ['start' => "{$day}T08:00:00+01:00", 'end' => "{$day}T12:00:00+01:00"], $days);

    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'free_time', 'slots' => ['from' => '2026-11-09', 'to' => '2026-11-15', 'windows' => $windows, 'unknown' => []]])['block']['slots'];

    expect(array_column($brief['windows'], 'n'))->toBe([1, 2, 3, 4, 5, 6])
        ->and(array_column($brief['windows'], 'day'))->toBe(['pondělí', 'úterý', 'čtvrtek', 'pátek', 'sobota', 'neděle'])
        ->and(array_keys($brief['windows'][2]))->toBe(['n', 'day', 'start', 'end'])
        ->and($brief['windows'][2])->toBe(['n' => 3, 'day' => 'čtvrtek', ...$windows[2]]);
});

it('den v týdnu je den, který řemeslník v bloku vidí, ne den podle UTC', function (string $start, string $day) {
    $brief = app(BlockTypes::class)->brief(new Block('free_time', ['windows' => [['start' => $start, 'end' => $start]]]))->body();

    expect($brief['slots']['windows'][0]['day'])->toBe($day);
})->with([
    'po půlnoci, v UTC ještě čtvrtek' => ['2026-11-13T00:30:00+01:00', 'pátek'],
    'před půlnocí, v UTC stejný den' => ['2026-11-12T23:30:00+01:00', 'čtvrtek'],
    'letní čas: 22:30 UTC je už další den' => ['2026-07-01T00:30:00+02:00', 'středa'],
]);

it('týden: n je řádek dne, jak ho řemeslník vidí, ne termín', function () {
    $starts = ['2026-11-09T08:00:00+01:00', '2026-11-09T10:00:00+01:00', '2026-11-09T13:00:00+01:00', '2026-11-11T09:00:00+01:00', '2026-11-12T14:00:00+01:00'];
    $parts = array_map(fn (string $start) => ['start' => $start, 'end' => $start], $starts);

    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'schedule_week', 'slots' => ['from' => '2026-11-09', 'to' => '2026-11-15', 'appointments' => array_map(fn (array $part) => [...shownPart(0), ...$part], $parts)]])['block']['slots']['appointments'];

    expect(array_column($brief, 'n'))->toBe([1, 1, 1, 2, 3])
        ->and(array_column($brief, 'day'))->toBe(['pondělí', 'pondělí', 'pondělí', 'středa', 'čtvrtek'])
        ->and(array_keys($brief[3]))->toBe(['n', 'day', 'start', 'end', 'kind', 'state', 'customer', 'job']);
});

it('týden: položka bez platného času do žádného řádku nepatří a číslování nezmění', function () {
    $brief = app(BlockTypes::class)->brief(new Block('schedule_week', ['appointments' => [
        ['start' => '2026-11-09T08:00:00+01:00', 'job' => 'Pondělí'],
        ['start' => 've čtvrtek ráno', 'job' => 'Čas slovy'],
        ['job' => 'Bez času'],
        ['start' => '2026-11-11T09:00:00+01:00', 'job' => 'Středa'],
    ]]))->body()['slots']['appointments'];

    expect($brief)->toBe([
        ['n' => 1, 'day' => 'pondělí', 'start' => '2026-11-09T08:00:00+01:00', 'job' => 'Pondělí'],
        ['start' => 've čtvrtek ráno', 'job' => 'Čas slovy'],
        ['job' => 'Bez času'],
        ['n' => 2, 'day' => 'středa', 'start' => '2026-11-11T09:00:00+01:00', 'job' => 'Středa'],
    ]);
});

it('týden: strop ořízne termíny, řádky dnů se počítají z těch, které se vešly', function () {
    $brief = app(BlockTypes::class)->brief(new Block('schedule_week', ['appointments' => [
        ...array_fill(0, 6, ['start' => '2026-11-09T08:00:00+01:00']),
        ...array_fill(0, 6, ['start' => '2026-11-10T08:00:00+01:00']),
    ]]))->body()['slots'];

    expect(array_column($brief['appointments'], 'n'))->toBe([1, 1, 1, 1, 1, 1, 2, 2, 2, 2])
        ->and($brief['omitted'])->toBe(2);
});

it('týden: pořadí řádku je podle kalendáře, i když termíny přijdou přeházené', function () {
    $brief = app(BlockTypes::class)->brief(new Block('schedule_week', ['appointments' => [
        ['start' => '2026-11-11T08:00:00+01:00'],
        ['start' => '2026-11-09T08:00:00+01:00'],
    ]]))->body()['slots']['appointments'];

    expect(array_column($brief, 'n'))->toBe([2, 1]);
});

it('návštěvy: n 1 je ta nejnovější, jak je řemeslník vidí nahoře', function () {
    $newer = ['start' => '2026-11-05T08:00:00+01:00', 'end' => '2026-11-05T09:00:00+01:00'];
    $older = ['start' => '2026-10-13T08:00:00+02:00', 'end' => '2026-10-13T09:00:00+02:00'];

    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'visits', 'slots' => ['customer' => 'Jana Nováková', 'customer_short' => 'Jana', 'visits' => [[...shownPart(0), ...$newer], [...shownPart(1), ...$older]]]])['block']['slots']['visits'];

    expect(array_column($brief, 'n'))->toBe([1, 2])
        ->and(array_column($brief, 'start'))->toBe([$newer['start'], $older['start']])
        ->and(array_column($brief, 'day'))->toBe(['čtvrtek', 'úterý']);
});

it('strop platí i se seznamem v pořadí: čísla jen u vešlých položek, texty do 80 znaků', function () {
    $long = str_repeat('Š', 300);
    $parts = array_map(fn (int $index) => shownPart($index, $long, $long), range(0, 29));

    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'schedule_day', 'slots' => ['date' => '2026-11-10', 'appointments' => $parts]])['block']['slots'];

    expect(array_column($brief['appointments'], 'n'))->toBe(range(1, 10))
        ->and($brief['omitted'])->toBe(20)
        ->and(mb_strlen($brief['appointments'][0]['job']))->toBe(80)
        ->and(strlen(json_encode($brief, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))->toBeLessThan(5000);
});

it('starý blok: položka bez platného času má pořadí, den ne; co není položka, se nepočítá', function () {
    $brief = app(BlockTypes::class)->brief(new Block('schedule_day', ['appointments' => [
        ['job' => 'Bez času'],
        'není položka',
        ['start' => 've čtvrtek ráno', 'job' => 'Čas slovy'],
    ]]))->body();

    expect($brief['slots']['appointments'])->toBe([
        ['n' => 1, 'job' => 'Bez času'],
        ['n' => 2, 'start' => 've čtvrtek ráno', 'job' => 'Čas slovy'],
    ]);
});

it('uložený blok zůstává beze změny: plné záznamy nesou jeho sloty bez pořadí a dne', function () {
    $scene = Appointments::scene();
    $slots = ['date' => '2026-11-10', 'appointments' => shownParts(2)];
    shownBrief($scene, 'block', ['type' => 'schedule_day', 'slots' => $slots]);

    $full = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(EntryDigest::class)->fulls(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));

    expect($full[array_key_last($full)]['block'])->toEqual(['type' => 'schedule_day', 'slots' => $slots]);
});

it('věta před nástrojem je u bloku i u odpovědi, se stropem 200 znaků', function () {
    $scene = Appointments::scene();
    $thinking = ['text' => str_repeat('Š', 500), 'duration_ms' => 800];

    expect(mb_strlen(shownBrief($scene, 'text_assistant', ['text' => 'Hotovo.', 'thinking' => $thinking])['thinking']))->toBe(200)
        ->and(shownBrief($scene, 'block', [...Conversations::block(), 'thinking' => ['text' => 'Mrknu do kalendáře.', 'duration_ms' => 800]])['thinking'])->toBe('Mrknu do kalendáře.')
        ->and(shownBrief($scene, 'text_assistant', ['text' => 'Bez nástroje.']))->not->toHaveKey('thinking');
});

it('starý blok: druh, který registr nezná, nese jen jméno a chybějící sloty výtah nerozbijí', function () {
    $blocks = app(BlockTypes::class);

    expect($blocks->brief(new Block('retired', ['anything' => 'x']))->body())->toBe(['type' => 'retired', 'slots' => []])
        ->and($blocks->brief(new Block('schedule_day', []))->body())->toBe(['type' => 'schedule_day', 'slots' => ['appointments' => []]]);
});
