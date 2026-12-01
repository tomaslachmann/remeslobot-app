<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ScheduleEntries;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Rozvrh dne, týdne a měsíce nese i obsazení a nepřítomnosti (#1692, rozhodnutí zakladatele 1. 12. 2026: „Rozvrh
 * ukáže vše“): model dostane vedle `appointments` seznam `entries` z téhož zdroje jako `list_calendar_entries`, takže
 * „co mám ve čtvrtek?“ je jedno volání. Blok pro aplikaci se nemění. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | den s termínem, obsazením i nepřítomností | jedno volání, `appointments` i `entries` s id, druhem a dnem v týdnu; blok bez `entries` |
 * | den jen s obsazením, bez termínů | `appointments` prázdné, `entries` neprázdné |
 * | záznam přibyl mezi zprávami po výpisu | ve výsledku rozvrhu je |
 * | týden a měsíc | záznamy jen z rozsahu, nepřítomnost přes víc dnů je jednou |
 * | záznamů je víc než strop | `entries_total` a věta `note`, ořez jako u výpisu |
 * | cizí firma a kolega | jejich záznamy ve výsledku nejsou |
 * | popisy tří nástrojů | říkají, že záznamy jsou ve výsledku |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Tah, ve kterém model zavolá rozvrh `$tool`; vrátí tělo výsledku, který dostal.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function scheduleBody(Appointments $scene, string $tool, array $input): array
{
    $model = ToolMemories::say($scene, 'Co mám ve čtvrtek?', Reply::withToolCall($tool, $input));
    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeFalse();

    return json_decode(substr($text, 0, strpos($text, "\n\nV tomto tahu") ?: null), true, flags: JSON_THROW_ON_ERROR)['body'];
}

/** Obsazení člena scény s id `$id` v rozsahu `$during` (např. `[2026-11-12 09:00+01,2026-11-12 10:30+01)`). */
function busy(Appointments $scene, string $id, string $during): void
{
    $scene->calendarRow('busy_times', ['id' => $id, 'source' => 'said', 'during' => $during]);
}

it('den s termínem, obsazením i nepřítomností: jedno volání nese všechno, blok pro aplikaci záznamy nenese', function () {
    $appointment = $this->scene->agreed(Appointments::slot('2026-11-12 08:00'));
    $busy = (string) Str::uuid7();
    $absence = (string) Str::uuid7();
    busy($this->scene, $busy, '[2026-11-12 14:00+01,2026-11-12 15:30+01)');
    $this->scene->calendarRow('absences', ['id' => $absence, 'state' => 'active', 'version' => 1, 'during' => '[2026-11-12,2026-11-14)']);

    $body = scheduleBody($this->scene, DayScheduleTool::NAME, ['date' => '2026-11-12']);

    expect(array_column($body['appointments'], 'appointment_id'))->toBe([$appointment])
        ->and($body['entries_total'])->toBe(2)
        ->and(array_column($body['entries'], 'kind', 'id'))->toBe([$absence => 'absence', $busy => 'busy_time'])
        ->and(array_column($body['entries'], 'cancellable', 'id'))->toBe([$absence => true, $busy => true])
        ->and(array_column($body['entries'], 'weekday', 'id')[$busy])->toBe('čtvrtek')
        ->and($body['entries'][1]['starts_at'])->toStartWith('2026-11-12T14:00')
        ->and($body)->not->toHaveKey('note')
        ->and(TradesmanTurns::lastBlock($this->scene)['slots'])->not->toHaveKey('entries');
    app(BlockTypes::class)->validate('schedule_day', TradesmanTurns::lastBlock($this->scene)['slots']);
});

it('den jen s obsazením, bez termínů: termíny jsou prázdné a obsazení je ve výsledku', function () {
    $busy = (string) Str::uuid7();
    busy($this->scene, $busy, '[2026-11-12 09:00+01,2026-11-12 10:30+01)');

    $body = scheduleBody($this->scene, DayScheduleTool::NAME, ['date' => '2026-11-12']);

    expect($body['appointments'])->toBe([])
        ->and(array_column($body['entries'], 'id'))->toBe([$busy]);
});

it('záznam přibyl mezi zprávami po výpisu: rozvrh ho ukáže, výpis z paměti není potřeba', function () {
    $first = (string) Str::uuid7();
    busy($this->scene, $first, '[2026-11-12 09:00+01,2026-11-12 10:00+01)');
    ToolMemories::say($this->scene, 'Co mám zapsané za obsazení?', ToolMemories::listing());
    $added = (string) Str::uuid7();
    busy($this->scene, $added, '[2026-11-12 11:00+01,2026-11-12 12:00+01)');
    TimeTravel::to($this, '2026-11-09 10:04');

    $body = scheduleBody($this->scene, DayScheduleTool::NAME, ['date' => '2026-11-12']);

    expect(array_column($body['entries'], 'id'))->toBe([$first, $added]);
});

it('týden a měsíc: záznamy jen z rozsahu, nepřítomnost přes víc dnů je jednou', function (string $tool, array $input, array $expected) {
    $ids = ['inside' => (string) Str::uuid7(), 'absence' => (string) Str::uuid7(), 'outside' => (string) Str::uuid7(), 'december' => (string) Str::uuid7()];
    busy($this->scene, $ids['inside'], '[2026-11-12 09:00+01,2026-11-12 10:00+01)');
    $this->scene->calendarRow('absences', ['id' => $ids['absence'], 'state' => 'active', 'version' => 1, 'during' => '[2026-11-18,2026-11-21)']);
    // Týden od 9. 11. do 15. 11. ho nemá, měsíc listopad ano; prosinec nemá ani jeden.
    busy($this->scene, $ids['outside'], '[2026-11-25 09:00+01,2026-11-25 10:00+01)');
    busy($this->scene, $ids['december'], '[2026-12-02 09:00+01,2026-12-02 10:00+01)');

    $body = scheduleBody($this->scene, $tool, $input);

    expect(array_column($body['entries'], 'id'))->toBe(array_map(fn (string $name) => $ids[$name], $expected))
        ->and($body['entries_total'])->toBe(count($expected));
})->with([
    'týden' => [WeekScheduleTool::NAME, ['date' => '2026-11-12'], ['inside']],
    'měsíc' => [MonthScheduleTool::NAME, ['month' => '2026-11'], ['inside', 'absence', 'outside']],
]);

it('záznamů je víc než strop: model dostane nejbližší, celkový počet a větu, co s tím', function () {
    $count = ListCalendarEntriesTool::MAX_LISTED + 2;
    for ($i = 0; $i < $count; $i++) {
        $day = sprintf('2026-11-%02d', intdiv($i, 2) + 1);
        $hour = 8 + ($i % 2);
        busy($this->scene, (string) Str::uuid7(), sprintf('[%s %02d:00+01,%s %02d:30+01)', $day, $hour, $day, $hour));
    }

    $body = scheduleBody($this->scene, MonthScheduleTool::NAME, ['month' => '2026-11']);

    expect($body['entries'])->toHaveCount(ListCalendarEntriesTool::MAX_LISTED)
        ->and($body['entries_total'])->toBe($count)
        ->and($body['note'])->toContain((string) ListCalendarEntriesTool::MAX_LISTED)->toContain(ListCalendarEntriesTool::NAME)->not->toContain('Zúž');
});

it('cizí firma a kolega: jejich obsazení a nepřítomnosti ve výsledku nejsou', function () {
    $mine = (string) Str::uuid7();
    // Týž uživatel je členem i druhé firmy: její záznamy odfiltruje jen firma tahu (RLS).
    [$first, $second] = Companies::two();
    $owner = Companies::memberOfBoth($first, $second);
    $own = Appointments::scene($first, workerId: $owner->id);
    $foreign = Appointments::scene($second, '602111222', workerId: $owner->id);
    busy($own, $mine, '[2026-11-12 09:00+01,2026-11-12 10:00+01)');
    $colleague = Companies::user();
    Companies::addMember($first, $colleague, 'member');
    $ofColleague = new Appointments($first, $colleague->id, $own->customerId, $own->jobId);
    busy($ofColleague, (string) Str::uuid7(), '[2026-11-12 11:00+01,2026-11-12 12:00+01)');
    $ofColleague->calendarRow('absences', ['id' => (string) Str::uuid7(), 'state' => 'active', 'version' => 1, 'during' => '[2026-11-12,2026-11-13)']);
    busy($foreign, (string) Str::uuid7(), '[2026-11-12 13:00+01,2026-11-12 14:00+01)');
    Turns::drainEvents();

    $body = scheduleBody($own, DayScheduleTool::NAME, ['date' => '2026-11-12']);

    expect(array_column($body['entries'], 'id'))->toBe([$mine]);
});

it('popisy tří nástrojů říkají, že obsazení a nepřítomnosti jsou ve výsledku', function () {
    $tools = collect(app(TurnTools::class)->forMode(AssistantMode::Tradesman))->mapWithKeys(fn ($tool) => [$tool->name() => $tool->definition()->description]);

    foreach ([DayScheduleTool::NAME, WeekScheduleTool::NAME, MonthScheduleTool::NAME] as $name) {
        expect($tools[$name])->toContain(ScheduleEntries::DESCRIPTION)->toContain('zavolej rozvrh vždy znovu');
    }
    // Id ke zrušení je i z rozvrhu, ne jen z výpisu a zápisu.
    expect($tools[CancelCalendarEntryTool::NAME])->toContain('z `entries` ve výsledku rozvrhu')
        ->and($tools[ListCalendarEntriesTool::NAME])->toContain('rozvrhu');
});

it('odvozený fake: „to odpolední zruš“ po rozvrhu vezme id ze záznamu v paměti, bez výpisu', function () {
    $morning = (string) Str::uuid7();
    $afternoon = (string) Str::uuid7();
    busy($this->scene, $morning, '[2026-11-12 09:00+01,2026-11-12 10:30+01)');
    busy($this->scene, $afternoon, '[2026-11-12 14:00+01,2026-11-12 15:30+01)');
    ToolMemories::say($this->scene, 'Co mám ve čtvrtek?', Reply::withToolCall(DayScheduleTool::NAME, ['date' => '2026-11-12']));
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'To odpolední zruš.', function (Prompt $prompt): Reply {
        $entries = json_decode(ToolMemories::remembered($prompt, DayScheduleTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
        $afternoon = array_values(array_filter($entries, fn (array $entry) => str_starts_with($entry['starts_at'] ?? '', '2026-11-12T14:00')));

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $afternoon[0]['id'] ?? 'nevim']);
    });

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->pluck('id')->all()))->toBe([$morning]);
});
