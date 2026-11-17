<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

/*
 * Okno řetězu selhání (#1093, S4 review #1125): plánovač nebudí podnět, který poslední tah `watcher`
 * nezabral, jen dokud řetěz jobů může žít ({@see RecoverAssistantTurn::chainSeconds()}). Po okně
 * začne nový řetěz od kola 0, ať řetěz došel na strop, nebo kolo vypršelo bez tahu.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class, RecoverAssistantTurn::class]);
});

/** @return array{Company, string, string} firma, místnost a zralý podnět druhu `$kind` */
function windowRoom(CueKind $kind): array
{
    $company = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    $cue = CompanyActions::run($company, new RecordCue('room', $room, $kind, "{$kind->value}:1", now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'] ?? null;

    return [$company, $room, (string) $cue];
}

function windowTurn(Company $company, string $room): AssistantTurn
{
    return app(TurnJournal::class)->start($company->id, AssistantMode::Watcher, 'room', $room, null, null, 'test-1', CueStart::TRIGGER)
        ?? throw new LogicException('tah nevznikl');
}

/**
 * Tahy subjektu skončily před `$seconds` sekundami (čas databáze, jako okno) a o tolik později běží
 * i plánovač (podnět musí být po okně pořád k probuzení). Skončený tah měnit nejde (trigger
 * `assistant_turns_finished`), stáří posune vlastník schématu v transakci s vypnutým triggerem.
 */
function windowAge(string $room, int $seconds): void
{
    DB::connection(Connections::OWNER)->transaction(function (Connection $owner) use ($room, $seconds) {
        $owner->statement('alter table assistant_turns disable trigger assistant_turns_finished');
        $aged = $owner->table('assistant_turns')->where(['subject_type' => 'room', 'subject_id' => $room])
            ->update(['updated_at' => DB::raw("now() - make_interval(secs => {$seconds})")]);
        $owner->statement('alter table assistant_turns enable trigger assistant_turns_finished');
        expect($aged)->toBeGreaterThan(0);
    });
    test()->travel($seconds)->seconds();
}

/**
 * Další průchod plánovače (o hodinu později, po značce `wake_requested_at` z minulého průchodu) zkusí
 * podnět probudit; vrátí, jestli poslal job kola 0. Probuzený i zablokovaný podnět dostane značku průchodu
 * (`wake_requested_at` = teď), která odloží další kontrolu. Okno řetězu měří čas databáze, ten posouvá {@see windowAge()}.
 */
function windowWakes(Company $company, string $cueId): bool
{
    test()->travel(1)->hours();
    Queue::fake([RunAssistantTurn::class]);
    $queued = CompanyActions::run($company, new WakeCue($cueId))->data['queued'] ?? null;
    $pushed = Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->mode, $job->round] === [AssistantMode::Watcher, 0])->count();
    $mark = CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($cueId)->wake_requested_at);
    expect($pushed)->toBe($queued === true ? 1 : 0)
        ->and($mark?->getTimestamp())->toBe(now()->getTimestamp());

    return $queued === true;
}

it('plánovač nebudí podnět, který poslední tah nezabral, uvnitř okna řetězu; nový podnět z konzumenta ano', function (TurnState $ended, bool $woken) {
    [$a, $room, $cue] = windowRoom(CueKind::Revisit);
    app(TurnJournal::class)->finish(windowTurn($a, $room), $ended, $ended === TurnState::Failed ? 'retries_exhausted' : null);

    expect(windowWakes($a, $cue))->toBe($woken);

    $fresh = CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    expect(CompanyActions::run($a, new WakeCue((string) ($fresh->data['cue_id'] ?? ''), immediate: true))->data['queued'] ?? null)->toBeTrue();
})->with([
    'tah selhal před zabráním' => [TurnState::Failed, false],
    'prázdné zabrání (tah done)' => [TurnState::Done, true],
]);

it('řetěz došel na strop kol: podnět plánovač probudí až po okně řetězu, od kola 0', function (CueKind $kind) {
    [$a, $room, $cue] = windowRoom($kind);
    $turn = windowTurn($a, $room);
    Log::spy();

    (new RecoverAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher, $turn->id, 0, RecoverAssistantTurn::ROUNDS - 1))->handle(app(AssistantTurns::class));

    Log::shouldHaveReceived('critical')->withArgs(fn (string $text) => str_contains($text, 'strop kol'));
    expect(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher))->toHaveCount(0)
        ->and(windowWakes($a, $cue))->toBeFalse();

    windowAge($room, RecoverAssistantTurn::chainSeconds() - 60);
    expect(windowWakes($a, $cue))->toBeFalse();

    windowAge($room, RecoverAssistantTurn::chainSeconds() + 60);
    expect(windowWakes($a, $cue))->toBeTrue();
})->with([CueKind::Timer, CueKind::Revisit]);

it('kolo řetězu vypršelo ve frontě bez tahu (worker stál): po okně řetězu podnět zachrání plánovač', function () {
    [$a, $room, $cue] = windowRoom(CueKind::Timer);
    app(TurnJournal::class)->finish(windowTurn($a, $room), TurnState::Failed, 'retries_exhausted');

    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher, 3))->failed();
    $recover = Queue::pushed(RecoverAssistantTurn::class)->first() ?? throw new LogicException('úklid nevznikl');
    Queue::fake([RunAssistantTurn::class]);
    app()->call([$recover, 'handle']);

    expect([$recover->turnId, Queue::pushed(RunAssistantTurn::class)->count()])->toBe([null, 0])
        ->and(windowWakes($a, $cue))->toBeFalse();

    windowAge($room, RecoverAssistantTurn::chainSeconds() + 60);
    expect(windowWakes($a, $cue))->toBeTrue();
});
