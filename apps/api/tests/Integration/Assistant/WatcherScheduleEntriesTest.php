<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CancelsCalendarEntries;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WeekSchedule\WeekScheduleTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Risk\GrantedAreas;

/*
 * Hlídač vidí v rozvrhu obsazení a nepřítomnosti řemeslníka (#1701, zakladatel 1. 12. 2026: „Ano, samostatným
 * ticketem (Doporučeno)“). Záznamy vydá jen nástroj se značkou `ReadsCalendarEntries` (typem; stranu zákazníka hlídá
 * `CalendarEntriesToolsTest`), `cancellable` jen tahu s nástrojem `CancelsCalendarEntries` (i s podmíněnou nabídkou),
 * ne podle jména nástroje ani režimu. Co Hlídač smí napsat zákazníkovi, se nemění. Šev 3 se slepým fakem; „teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | rozvrh v tahu řemeslníka a Hlídače | záznamy s `cancellable` / záznamy bez `cancellable` |
 * | nástroj se schopností zrušit se tahu nenabízí / nabízí (podmíněná nabídka) | bez `cancellable` / s ním |
 * | omluva zákazníkovi po rozvrhu se záznamy, záznam jako tvrzení šablony | tvrzení odmítnuto; omluva o obsazení ani nepřítomnosti nic neříká |
 * | vlastní text zákazníkovi po rozvrhu se záznamy | kontrola záznamy jako oporu nedostane, text bez opory neodejde |
 *
 * TODO(#746): eval, že Hlídač při srážce nenavrhne den nepřítomnosti ani obsazený čas a zákazníkovi o nich nepíše,
 * a že na ranní a večerní poradě nenabídne práci na den nepřítomnosti (testy tu dokládají jen data, ne chování).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install(granted: true, onlyType: AppointmentsArea::class);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->busy = (string) Str::uuid7();
    $this->absence = (string) Str::uuid7();
    $this->scene->calendarRow('busy_times', ['id' => $this->busy, 'source' => 'said', 'during' => '[2026-11-11 12:00+01,2026-11-11 13:00+01)']);
    $this->scene->calendarRow('absences', ['id' => $this->absence, 'state' => 'active', 'version' => 1, 'during' => '[2026-11-13,2026-11-14)']);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Tělo výsledku rozvrhu týdne, zavolaného rovnou v běhu `$run` (bez tahu a brány).
 *
 * @return array<string, mixed>
 */
function directWeek(ToolRun $run): array
{
    $outcome = RecordTools::call($run, WeekScheduleTool::NAME, ['date' => '2026-11-12']);
    expect($outcome->isError)->toBeFalse();

    return RecordTools::body($outcome->text);
}

/** @return list<RoomMessage> odchozí zprávy zákazníkovi z místnosti scény */
function watcherSent(Appointments $scene): array
{
    return Outbound::outgoing($scene->company, WatcherThoughts::room($scene));
}

it('schopnost zrušit: řemeslník dostane záznamy s cancellable, Hlídač bez něj', function (AssistantMode $mode, bool $owner, array $cancellable) {
    $scene = $this->scene;
    $actor = $owner ? Actor::assistantFor($scene->company->id, $scene->workerId) : Actor::assistant($scene->company->id);

    $body = directWeek(RecordTools::run($scene, $mode, $actor));

    expect(array_column($body['entries'], 'id'))->toBe([$this->busy, $this->absence])
        ->and(array_map(fn (array $entry) => $entry['cancellable'] ?? null, $body['entries']))->toBe($cancellable);
})->with([
    'řemeslník' => [AssistantMode::Tradesman, true, [true, true]],
    'Hlídač' => [AssistantMode::Watcher, false, [null, null]],
]);

it('podmíněná nabídka: nástroj se schopností zrušit, který se tahu nenabízí, cancellable nedá', function (bool $offered) {
    $tool = new class implements CancelsCalendarEntries, ConditionalOffer
    {
        public static bool $offered = false;

        public function name(): string
        {
            return 'test_calendar_canceller';
        }

        public function definition(): Tool
        {
            return new Tool($this->name(), 'Testovací zrušení záznamu.', '{"type":"object","properties":{}}');
        }

        public function riskType(): string
        {
            return self::class;
        }

        public function person(ToolCall $call, AssistantTurn $turn): ?string
        {
            return null;
        }

        public function defer(ToolCall $call, ToolRun $run): null
        {
            return null;
        }

        public function modes(): array
        {
            return [AssistantMode::Watcher];
        }

        public function offered(AssistantTurn $turn): bool
        {
            return self::$offered;
        }

        public function run(ToolCall $call, ToolRun $run): ToolOutcome
        {
            return ToolOutcome::error('Jen test.');
        }
    };
    $tool::$offered = $offered;
    app()->instance('test.calendar_canceller', $tool);
    app()->tag(['test.calendar_canceller'], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);

    $body = directWeek(RecordTools::run($this->scene, AssistantMode::Watcher, Actor::assistant($this->scene->company->id)));

    expect(array_column($body['entries'], 'id'))->toBe([$this->busy, $this->absence])
        ->and(array_map(fn (array $entry) => array_key_exists('cancellable', $entry), $body['entries']))->toBe([$offered, $offered]);
})->with(['nabízí se' => [true], 'nenabízí se' => [false]]);

it('omluva zákazníkovi po rozvrhu se záznamy: záznam jako tvrzení odmítnut, omluva o obsazení ani nepřítomnosti nic neříká', function () {
    $scene = $this->scene;
    $held = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    app(EventConsumers::class)->run();
    WatcherThoughts::cue($scene);

    $model = FakeModel::swap([
        Reply::withToolCall(WeekScheduleTool::NAME, ['date' => '2026-11-12'], id: 'call_week'),
        // Záznam z rozvrhu jako opora šablony: nástroj ho jako termín nenajde.
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ApologyTwoSlotsTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $this->absence]]], id: 'call_entry'),
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ApologyTwoSlotsTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $held]]], id: 'call_apology'),
        ReplyTurns::silent(),
    ]);
    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);
    $results = ReplyTurns::results($model);
    $sent = watcherSent($scene);

    expect(array_column(json_decode(substr($results[0][0], 0, strpos($results[0][0], "\n\nV tomto tahu") ?: null), true, flags: JSON_THROW_ON_ERROR)['body']['entries'], 'id'))->toBe([$this->busy, $this->absence])
        ->and($results[1][1])->toBeTrue()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->template)->toBe(ApologyTwoSlotsTemplate::NAME)
        // Obsazený čas ani den nepřítomnosti v nabídce nejsou (pojistka `CompanyCalendar`) a o nich zpráva nic neříká.
        ->and($sent[0]->body)->toContain('12. listopadu v 8:00')
        ->not->toContain('11. listopadu ve 12:00')->not->toContain('13. listopadu')
        ->not->toContain($this->busy)->not->toContain($this->absence)
        ->not->toContain('nepřítom')->not->toContain('dovolen')->not->toContain('obsazen');
});

it('vlastní text zákazníkovi po rozvrhu se záznamy: kontrola záznamy jako oporu nedostane a text bez opory neodejde', function () {
    $scene = $this->scene;
    WatcherThoughts::cue($scene);
    $text = 'Pan Hájek je v pátek na dovolené a ve středu v poledne má obsazeno, ozve se vám potom.';

    $model = FakeModel::swap([
        Reply::withToolCall(WeekScheduleTool::NAME, ['date' => '2026-11-12'], id: 'call_week'),
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => $text, 'topic' => 'messages'], id: 'call_write'),
        ReplyTurns::checkFinds('Pan Hájek je v pátek na dovolené'),
        ReplyTurns::silent(),
    ]);
    Turns::run($scene->company, WatcherThoughts::room($scene), AssistantMode::Watcher);
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
    $input = ReplyTurns::checkInput($checks[0]);

    expect($checks)->toHaveCount(1)
        ->and($input['reply'])->toBe($text)
        ->and(json_encode([$input['claims'], $input['facts']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
        ->not->toContain($this->busy)->not->toContain($this->absence)
        ->not->toContain('busy_time')->not->toContain('absence')->not->toContain('2026-11-13')
        ->and(ReplyTurns::results($model)[1][1])->toBeTrue()
        ->and(watcherSent($scene))->toBe([]);
});
