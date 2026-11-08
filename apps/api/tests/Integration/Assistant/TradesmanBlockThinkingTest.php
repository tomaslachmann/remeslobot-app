<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Přemýšlení u posledního bloku tahu (#760): když Bára tah zakončí jen blokem bez závěrečné věty,
 * její přemýšlení zůstane u bloku, aby řádek „Přemýšlela X s“ fungoval i po návratu do rozhovoru.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

function freeTimeOn(string $day, string $text = ''): Reply
{
    return Reply::withToolCall(FreeTimeTool::NAME, ['from' => $day, 'to' => $day], text: $text);
}

/** @return list<array<string, mixed>> */
function blocksOf(Appointments $scene): array
{
    return array_values(array_filter(TradesmanTurns::api($scene), fn (array $entry) => $entry['kind'] === 'block'));
}

it('tah končící jedním blokem: čtení rozhovoru vrátí přemýšlení u bloku s textem a délkou', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('')]);

    [$block] = blocksOf($scene);

    expect($block['thinking']['text'])->toBe('Mrknu do kalendáře.')
        ->and($block['thinking']['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($block['block']['type'])->toBe('free_time');
});

it('dva bloky: přemýšlení je jen u posledního', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám volno?', [
        freeTimeOn('2026-11-10', 'Nejdřív úterý.'),
        freeTimeOn('2026-11-11', 'Ještě středa.'),
        Reply::withText(''),
    ]);

    [$first, $last] = blocksOf($scene);

    expect($first['thinking'])->toBeNull()
        ->and($last['thinking']['text'])->toBe("Nejdřív úterý.\n\nJeště středa.");
});

it('tah se závěrečným textem: přemýšlení je u textu, blok ho nemá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('Zítra máš volno.')]);

    $entries = TradesmanTurns::api($scene);

    expect($entries[1]['kind'])->toBe('block')
        ->and($entries[1]['thinking'])->toBeNull()
        ->and($entries[2]['kind'])->toBe('text_assistant')
        ->and($entries[2]['thinking']['text'])->toBe('Mrknu do kalendáře.');
});

it('tah bez bloku i bez závěrečného textu nic neuloží a nespadne', function () {
    $scene = Appointments::scene();
    // Rozsah pozpátku: nástroj skončí chybou, blok nevznikne.
    $replies = [Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-12', 'to' => '2026-11-10'], text: 'Mrknu do kalendáře.'), Reply::withText('')];

    TradesmanTurns::ask($scene, 'Kdy mám volno?', $replies);

    expect(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user'])
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('tah, který došel na strop nástrojů a má blok, nechá přemýšlení u posledního bloku včetně textu poslední odpovědi', function () {
    $scene = Appointments::scene();
    $days = ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-16', '2026-11-17', '2026-11-18'];
    TradesmanTurns::ask($scene, 'Kdy mám volno?', [
        freeTimeOn('2026-11-09', 'Začnu dneškem.'),
        ...array_map(fn (string $day) => freeTimeOn($day), array_slice($days, 0, -1)),
        freeTimeOn(end($days), 'A poslední den.'),
    ]);

    $blocks = blocksOf($scene);

    expect($blocks)->toHaveCount(8)
        ->and(array_column(array_slice($blocks, 0, -1), 'thinking'))->each->toBeNull()
        ->and(end($blocks)['thinking']['text'])->toBe("Začnu dneškem.\n\nA poslední den.")
        ->and(Turns::handoffs($scene->company)[0]['payload']['reason'])->toBe('tool_limit');
});

it('obnovený tah: pád až po zápisu přemýšlení, nový běh dá stejný výsledek a žádný dvojí zápis', function () {
    $scene = Appointments::scene();
    Turns::breakTurnEnd();

    expect(fn () => TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10', 'Mrknu do kalendáře.'), Reply::withText('')]))->toThrow(TurnFailed::class);
    [$first] = blocksOf($scene);

    Turns::repairInserts();
    FakeModel::swap([]);
    TradesmanTurns::run($scene);

    [$block] = blocksOf($scene);

    expect($first['thinking']['text'])->toBe('Mrknu do kalendáře.')
        ->and($block['thinking'])->toBe($first['thinking'])
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AttachEntryThinking::class)->count()))->toBe(1)
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});

it('blok bez přemýšlení zůstává platný: tah, který před nástrojem nic nenapsal, ho nemá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [freeTimeOn('2026-11-10'), Reply::withText('')]);

    expect(blocksOf($scene)[0]['thinking'])->toBeNull()
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AttachEntryThinking::class)->count()))->toBe(0);
});
