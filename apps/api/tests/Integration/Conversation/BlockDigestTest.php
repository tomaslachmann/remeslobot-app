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
        'den' => ['schedule_day', ['date' => '2026-11-10', 'appointments' => shownParts(2)], ['date' => '2026-11-10', 'appointments' => [briefPart(0), briefPart(1)]]],
        'týden' => ['schedule_week', ['from' => '2026-11-09', 'to' => '2026-11-15', 'appointments' => shownParts(1)], ['from' => '2026-11-09', 'to' => '2026-11-15', 'appointments' => [briefPart(0)]]],
        'měsíc' => ['schedule_month', ['month' => '2026-11', 'appointments' => shownParts(1)], ['month' => '2026-11', 'appointments' => [briefPart(0)]]],
        'návštěvy' => ['visits', ['customer' => 'Jana Nováková', 'customer_short' => 'Jana', 'visits' => shownParts(1)], ['customer' => 'Jana Nováková', 'visits' => [briefPart(0)]]],
        'volno' => [
            'free_time',
            ['from' => '2026-11-10', 'to' => '2026-11-10', 'windows' => [['start' => '2026-11-10T08:00:00+01:00', 'end' => '2026-11-10T09:00:00+01:00']], 'unknown' => ['busy_time']],
            ['from' => '2026-11-10', 'to' => '2026-11-10', 'unknown' => ['busy_time'], 'windows' => [['start' => '2026-11-10T08:00:00+01:00', 'end' => '2026-11-10T09:00:00+01:00']]],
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
    [, $block, $answer] = json_decode(explode("\n", $model->prompts()[0]->system, 2)[1], true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];

    expect($block['block']['type'])->toBe('schedule_day')
        ->and($block['block']['slots']['date'])->toBe('2026-11-10')
        ->and(array_column($block['block']['slots']['appointments'], 'start'))->toBe([
            '2026-11-10T08:00:00+01:00', '2026-11-10T10:00:00+01:00', '2026-11-10T13:00:00+01:00', '2026-11-10T15:00:00+01:00',
        ])
        ->and($block['block']['slots']['appointments'][2])->not->toHaveKey('appointment_id')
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

it('seznam, který se vejde, nepřidá údaj o zbytku', function () {
    $brief = shownBrief(Appointments::scene(), 'block', ['type' => 'schedule_day', 'slots' => ['date' => '2026-11-10', 'appointments' => shownParts(10)]])['block']['slots'];

    expect($brief['appointments'])->toHaveCount(10)
        ->and($brief)->not->toHaveKey('omitted');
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
