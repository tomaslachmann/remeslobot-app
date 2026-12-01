<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Assistant\Tools\MonthSchedule\MonthScheduleTool;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Calendar\Actions\CancelCalendarEntry;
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
use Tests\Support\CompanyActions;

/*
 * Paměť nástrojů u kalendáře (#1666, rodič #1492): co nástroj kalendáře vrátil v dřívější zprávě (výpis záznamů s id,
 * id zapsaného záznamu), Bára ve druhé zprávě použije rovnou, bez nového výpisu. Odvozený fake: odpověď druhého tahu
 * je funkce, která id vyčte z bloku paměti v promptu ({@see ToolMemories::remembered()}); bez paměti test spadne.
 * Pravdu drží kód při zápisu: id z paměti se ověří proti databázi. „Teď“ je pondělí 9. 11. 2026 10:00, druhá zpráva
 * přijde v 10:04.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výpis kalendáře, pak „ten čtvrteční odpolední zruš“ (dva čtvrteční záznamy) | `cancel_calendar_entry` s id z výpisu, zrušený je odpolední, bez nového výpisu |
 * | „zapiš doktora ve čtvrtek“, pak „zruš to“ | výsledek zápisu nese id záznamu, zrušení s ním, bez nového výpisu |
 * | záznam mezi tahy zrušen jinde (mimo tah) | zrušení s id z paměti vrátí chybu se jménem čtecího nástroje, tah pokračuje |
 * | „zapiš dovolenou“, pak „zruš ji“ | id z výsledku `record_absence`, nepřítomnost je ukončená |
 * | záznam zrušený mezi tahy je nepřítomnost | zrušení vrátí „už zrušeno“ a jmenuje čtecí nástroj, není to chyba |
 * | po výpisu dotaz „co mám ve čtvrtek?“ a Bára sáhne po rozvrhu | výsledek rozvrhu (den, týden i měsíc) řekne, že obsazení a nepřítomnosti v něm nejsou a čtou se přes `list_calendar_entries`; popis rozvrhu to nese taky |
 * | popisy nástrojů | výpis nevynucuje nové čtení, zrušení zná id ze zápisu |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();

    $this->morning = (string) Str::uuid7();
    $this->afternoon = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $this->morning, 'source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 10:30+01)']);
    $this->scene->calendarRow('busy_times', ['id' => $this->afternoon, 'source' => 'said', 'during' => '[2026-11-12 14:00+01,2026-11-12 15:30+01)']);

    $this->busyIds = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('busy_times')->orderBy('id')->pluck('id')->all());
    $this->absences = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->get(['id', 'state'])->map(fn (object $row) => (array) $row)->all());
    // Počet volání modelu v tahu: zrušení bez nového výpisu je jedno volání nástroje a závěrečná odpověď.
    $this->turnCalls = fn ($model): int => count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    // `cancel_calendar_entry` s id, které je v paměti u posledního volání `$tool` pod větou `$pattern` (nebo první uuid výsledku).
    $this->cancelRemembered = fn (string $tool, string $pattern = '~([0-9a-f-]{36})~') => function (Prompt $prompt) use ($tool, $pattern): Reply {
        preg_match($pattern, ToolMemories::remembered($prompt, $tool)['result'], $id);

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $id[1] ?? 'nevim']);
    };
});

afterEach(fn () => Turns::repairInserts());

it('výpis kalendáře, pak „ten čtvrteční odpolední zruš“: zruší se odpolední záznam z id v paměti, bez nového výpisu', function () {
    ToolMemories::say($this->scene, 'Co mám příští týden zapsané?', ToolMemories::listing());
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Ten čtvrteční odpolední zruš, odpadl.', function (Prompt $prompt): Reply {
        $entries = json_decode(ToolMemories::remembered($prompt, ListCalendarEntriesTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
        $afternoon = array_values(array_filter($entries, fn (array $entry) => str_starts_with($entry['starts_at'] ?? '', '2026-11-12T14:00')));

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $afternoon[0]['id'] ?? 'nevim']);
    });

    expect(($this->turnCalls)($model))->toBe(2)
        ->and(ReplyTurns::results($model))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(($this->busyIds)())->toBe([$this->morning]);
});

it('„zapiš doktora ve čtvrtek“, pak „zruš to“: id z výsledku zápisu, bez nového výpisu', function () {
    $first = ToolMemories::say($this->scene, 'Ve čtvrtek v 16 mám doktora.', Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-12', 'all_day' => false, 'from_time' => '16:00', 'to_time' => '17:00']));
    $written = array_values(array_diff(($this->busyIds)(), [$this->morning, $this->afternoon]));
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Ne, ten doktor nakonec odpadl, zruš to.', ($this->cancelRemembered)(RecordBusyTimeTool::NAME));

    expect($written)->toHaveCount(1)
        ->and(ReplyTurns::results($first)[0][0])->toContain($written[0])->toContain('entry_id')
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(($this->turnCalls)($model))->toBe(2)
        ->and(($this->busyIds)())->not->toContain($written[0])->toContain($this->morning, $this->afternoon)
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(1);
});

it('„zapiš dovolenou“, pak „zruš ji“: id z výsledku record_absence, nepřítomnost je ukončená', function () {
    $first = ToolMemories::say($this->scene, 'Od 23. do 27. 11. jsem na dovolené.', Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-23', 'return_date' => '2026-11-28']));
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Dovolená se ruší, zruš ji.', ($this->cancelRemembered)(RecordAbsenceTool::NAME));

    $rows = ($this->absences)();
    expect($rows)->toHaveCount(1)->and($rows[0]['state'])->toBe('ended')
        ->and(ReplyTurns::results($first)[0][0])->toContain($rows[0]['id'])
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(($this->turnCalls)($model))->toBe(2);
});

it('záznam z paměti mezitím zmizel: chyba jmenuje čtecí nástroj, nic se nezruší jinde a tah pokračuje', function () {
    ToolMemories::say($this->scene, 'Co mám příští týden zapsané?', ToolMemories::listing());
    // Záznam zruší řemeslník v aplikaci (stejná akce jako nástroj), mezi dvěma zprávami.
    expect(CompanyActions::run($this->scene->company, new CancelCalendarEntry($this->scene->workerId, $this->afternoon), actor: $this->scene->tradesman())->ok())->toBeTrue();
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Ten čtvrteční odpolední zruš.', function (Prompt $prompt): Reply {
        $entries = json_decode(ToolMemories::remembered($prompt, ListCalendarEntriesTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['entries'];
        $afternoon = array_values(array_filter($entries, fn (array $entry) => str_starts_with($entry['starts_at'] ?? '', '2026-11-12T14:00')));

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $afternoon[0]['id'] ?? 'nevim']);
    });

    expect(ReplyTurns::results($model)[0])->toBe([CancelCalendarEntryTool::UNKNOWN, false])
        ->and(CancelCalendarEntryTool::UNKNOWN)->toContain(ListCalendarEntriesTool::NAME)
        ->and(($this->busyIds)())->toBe([$this->morning])
        ->and(($this->turnCalls)($model))->toBe(2)
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(1);
});

it('nepřítomnost z paměti už je zrušená: výsledek není chyba, říká „už zrušeno“ a jmenuje čtecí nástroj', function () {
    ToolMemories::say($this->scene, 'Od 23. do 27. 11. jsem na dovolené.', Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-23', 'return_date' => '2026-11-28']));
    $absence = ($this->absences)()[0]['id'];
    expect(CompanyActions::run($this->scene->company, new CancelCalendarEntry($this->scene->workerId, $absence), actor: $this->scene->tradesman())->ok())->toBeTrue();
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Dovolená se ruší, zruš ji.', ($this->cancelRemembered)(RecordAbsenceTool::NAME));

    [$text, $error] = ReplyTurns::results($model)[0];
    expect($error)->toBeFalse()->and($text)->toStartWith('Záznam už byl zrušený, nic se nezměnilo.')->toContain(ListCalendarEntriesTool::NAME)
        ->and(CompanyActions::events($this->scene->company, 'calendar.entry_cancelled'))->toHaveCount(1);
});

it('opakovaný zápis téže věty vrátí id záznamu i při přehrání', function () {
    $call = Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-12', 'all_day' => false, 'from_time' => '16:00', 'to_time' => '17:00']);
    $model = ToolMemories::say($this->scene, 'Ve čtvrtek v 16 mám doktora.', $call, Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-12', 'all_day' => false, 'from_time' => '16:00', 'to_time' => '17:00'], id: 'call_again'));

    $written = array_values(array_diff(($this->busyIds)(), [$this->morning, $this->afternoon]));
    [$first, $again] = ReplyTurns::results($model);
    expect($written)->toHaveCount(1)->and($first[0])->toContain($written[0])
        ->and($again[0])->toStartWith('Obsazený čas už je zapsaný')->toContain($written[0]);
});

it('popisy nástrojů: výpis nevynucuje nové čtení a zrušení zná id ze zápisu', function () {
    $tools = collect(app(TurnTools::class)->forMode(AssistantMode::Tradesman))->mapWithKeys(fn ($tool) => [$tool->name() => $tool->definition()]);
    $list = $tools[ListCalendarEntriesTool::NAME]->description;
    $cancel = $tools[CancelCalendarEntryTool::NAME]->description;

    expect($list)->not->toContain('Zavolej před zrušením')->toContain('na otázku, co v kalendáři je, ho zavolej vždy znovu')
        ->and($cancel)->toContain(RecordBusyTimeTool::NAME)->toContain(RecordAbsenceTool::NAME)
        ->and($tools[CancelCalendarEntryTool::NAME]->parametersSchema)->toContain('z výsledku zápisu');
});

it('po výpisu a dotazu na den výsledek rozvrhu říká, že obsazení v něm nejsou a kde se čtou', function (string $tool, array $input) {
    ToolMemories::say($this->scene, 'Co mám zapsané za obsazení a nepřítomnosti na tenhle a příští týden?', ToolMemories::listing());
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($this->scene, 'Co mám ve čtvrtek?', Reply::withToolCall($tool::NAME, $input));

    $body = json_decode(ReplyTurns::results($model)[0][0], true, flags: JSON_THROW_ON_ERROR)['body'];
    expect($body['note'])->toStartWith(TradesmanCalendar::NOT_IN_SCHEDULE)->toContain(ListCalendarEntriesTool::NAME)
        ->and(app($tool)->definition()->description)->toContain(TradesmanCalendar::NOT_IN_SCHEDULE);
})->with([
    'den' => [DayScheduleTool::class, ['date' => '2026-11-12']],
    'týden' => [WeekScheduleTool::class, ['date' => '2026-11-12']],
    'měsíc' => [MonthScheduleTool::class, ['month' => '2026-11']],
]);
