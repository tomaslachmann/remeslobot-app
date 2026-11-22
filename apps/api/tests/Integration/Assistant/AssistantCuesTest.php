<?php

use App\Domain\Actions\AggregateLookup;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Assistant\Modes\Watcher\Cues\Events\CueRecorded;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\Schema\ForbiddenFields;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Tabulky testů #222 a #500 (schválil zakladatel 5. 11. 2026): kód jen pozná, že se stalo něco k zamyšlení,
 * a probudí parťáka; jestli se ozve, rozhodne on. Konzument vidí jen commitnuté události, proto
 * čistá databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
});

function runCueConsumers(): void
{
    app(EventConsumers::class)->run();
}

/** @return list<array{string, string}> subjekty jobů myslícího tahu */
function thinkingTurns(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId])->values()->all();
}

/** @return list<AssistantCue> */
function cuesOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::query()->orderBy('created_at')->get()->all()));
}

function lastEvent(Company $company, string $type): StoredEvent
{
    return CompanyContext::run($company->id, fn () => app(EventLog::class)->find((int) DB::table('domain_events')->where('type', $type)->max('seq')));
}

function roomOfPerson(Company $company, string $personId): string
{
    return CompanyContext::run($company->id, fn () => Room::query()->where('person_id', $personId)->firstOrFail()->id);
}

/** Novák, který zákazníkovi nabídl termín; vrátí scénu po zpracování události. */
function appointmentRequestedAtNovak(): Appointments
{
    $novak = Appointments::scene();
    runCueConsumers();
    $novak->held($novak->tradesman(), Appointments::slot('2026-11-11 09:00'));
    runCueConsumers();

    return $novak;
}

it('událost appointment.requested u Nováka: podnět event k místnosti Nováka a job watcher', function () {
    $novak = appointmentRequestedAtNovak();
    $room = roomOfPerson($novak->company, $novak->customerId);
    $event = lastEvent($novak->company, 'appointment.requested');
    $cues = cuesOf($novak->company);

    expect($cues)->toHaveCount(1)
        ->and($cues[0]->only(['subject_type', 'subject_id', 'kind', 'source_ref', 'status', 'drop_reason', 'merged_into', 'turn_id']))->toBe([
            'subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event, 'source_ref' => $event->id,
            'status' => CueStatus::Pending, 'drop_reason' => null, 'merged_into' => null, 'turn_id' => null,
        ])
        ->and((string) $cues[0]->local_date)->toBe((string) $event->localDate)
        ->and($cues[0]->due_at->equalTo($event->occurredAt))->toBeTrue()
        ->and(thinkingTurns($novak->company))->toBe([['room', $room]]);
    Queue::assertPushedOn('watcher', RunAssistantTurn::class);
});

/** Podnět z události `$event`. */
function cueFrom(Company $company, StoredEvent $event): ?AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->where('source_ref', $event->id)->first());
}

/** Řemeslník nabídl termín a do úterní lhůty ho zákazník nepotvrdil. */
function appointmentLeftUnconfirmed(Appointments $scene): void
{
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
}

it('událost termínu u Nováka: podnět event k místnosti Nováka a job watcher', function (string $type, Closure $happens) {
    RecordingOutbound::reset();
    $novak = Appointments::scene();
    runCueConsumers();

    $happens($novak);
    runCueConsumers();
    runCueConsumers();

    $room = roomOfPerson($novak->company, $novak->customerId);
    $cue = cueFrom($novak->company, lastEvent($novak->company, $type));

    expect($cue?->only(['subject_type', 'subject_id', 'kind', 'status']))->toBe(['subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event, 'status' => CueStatus::Pending])
        ->and(thinkingTurns($novak->company))->toHaveCount(count(cuesOf($novak->company)))
        ->and(thinkingTurns($novak->company))->toContain(['room', $room]);
})->with([
    'appointment.agreed' => ['appointment.agreed', fn (Appointments $s) => $s->agreed(Appointments::slot('2026-11-11 09:00'))],
    'appointment.cancelled' => ['appointment.cancelled', fn (Appointments $s) => Appointments::ok($s->cancel($s->customer(), $s->agreed(Appointments::slot('2026-11-11 09:00'))))],
    'appointment.released' => ['appointment.released', fn (Appointments $s) => Appointments::ok($s->release($s->tradesman(), $s->held($s->tradesman(), Appointments::slot('2026-11-11 09:00'))))],
    'appointment.hold_expiring' => ['appointment.hold_expiring', function (Appointments $s) {
        $s->held($s->tradesman(), Appointments::slot('2026-11-11 09:00'));
        test()->travelTo(Appointments::at('2026-11-10 09:00'));
        Appointments::timers();
    }],
    'appointment.unconfirmed' => ['appointment.unconfirmed', fn (Appointments $s) => appointmentLeftUnconfirmed($s)],
    'appointment.ended' => ['appointment.ended', function (Appointments $s) {
        $s->agreed(Appointments::slot('2026-11-11 09:00'));
        test()->travelTo(Appointments::at('2026-11-11 12:00'));
        Appointments::timers();
    }],
    'appointment.hold_extended' => ['appointment.hold_extended', function (Appointments $s) {
        appointmentLeftUnconfirmed($s);
        runCueConsumers();
        Proposals::answer($s->company, $s->workerId, $s->proposals('question')[0]->id, ['option' => 'wait']);
        runCueConsumers();
    }],
]);

it('appointment.released s důvodem lost_collision: podnět k místnosti zákazníka, který termín prohrál', function () {
    RecordingOutbound::reset();
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    runCueConsumers();
    $kept = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $lost = $dvorak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    runCueConsumers();
    runCueConsumers();

    // Srážku řemeslník rozhodne potvrzením dřívějšího podržení (#352, část 4a: otázka srážky z kódu není).
    Appointments::ok($novak->confirm($novak->tradesman(), $kept));
    runCueConsumers();
    runCueConsumers();

    $event = lastEvent($novak->company, 'appointment.released');
    $room = roomOfPerson($novak->company, $dvorak->customerId);

    expect($event->aggregateId)->toBe($lost)
        ->and($event->payload['reason'])->toBe('lost_collision')
        ->and(cueFrom($novak->company, $event)?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event])
        // Odložené pokusy o kartu srážky (#352, část 4c) ještě nejsou splatné, tah budí jen podněty z událostí.
        ->and(thinkingTurns($novak->company))->toHaveCount(count(array_filter(cuesOf($novak->company), fn (AssistantCue $cue) => $cue->kind === CueKind::Event)));
});

it('termín u zákazníka bez místnosti: podnět k zakázce a job watcher nad ní projde tahem bez pádu', function () {
    RecordingOutbound::reset();
    $scene = Appointments::scene();
    $customer = People::create($scene->company, 'Jan Novák', '777999888');
    $withoutRoom = new Appointments($scene->company, $scene->workerId, $customer, Jobs::create($scene->company, $customer));
    runCueConsumers();

    $withoutRoom->held($withoutRoom->tradesman(), Appointments::slot('2026-11-11 09:00'));
    runCueConsumers();

    $cue = cueFrom($scene->company, lastEvent($scene->company, 'appointment.requested'));

    expect($cue?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'job', 'subject_id' => $withoutRoom->jobId, 'kind' => CueKind::Event])
        ->and(thinkingTurns($scene->company))->toBe([['job', $withoutRoom->jobId]]);

    FakeModel::swap([ReplyTurns::silent()]);
    (new RunAssistantTurn($scene->company->id, 'job', $withoutRoom->jobId, AssistantMode::Watcher))->handle(app(AssistantTurns::class));

    expect(CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turns')->where('mode', 'watcher')->pluck('state')->all()))->toBe(['done'])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(thinkingTurns($scene->company))->toHaveCount(1);
});

it('táž událost zpracovaná podruhé: druhý podnět nevznikne (UNIQUE), druhý job ne', function () {
    $novak = appointmentRequestedAtNovak();
    $event = lastEvent($novak->company, 'appointment.requested');

    CompanyContext::run($novak->company->id, fn () => app(CueTrigger::class)->handle($event));
    runCueConsumers();

    expect(cuesOf($novak->company))->toHaveCount(1)
        ->and(thinkingTurns($novak->company))->toHaveCount(1)
        ->and(CompanyActions::events($novak->company, 'assistant.cue_recorded'))->toHaveCount(1);
});

it('zpráva zákazníka v místnosti bez „mluvím jen já“: podnět nevzniká, odpovídá tah customer', function () {
    $a = Companies::create('Hájek podlahy');
    runCueConsumers();
    $room = Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;

    runCueConsumers();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectId, $job->mode] === [$room, AssistantMode::Customer]);
    expect(cuesOf($a))->toBe([])->and(thinkingTurns($a))->toBe([]);

    // Řádek #222 „tah customer odpověděl“: skutečný tah s `reply_customer`, pak konzumenti.
    FakeModel::swap([
        Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => 'Kde vám kape?', 'claims' => []]),
        Reply::withText('{"checked":[]}'),
    ]);
    app(AssistantTurns::class)->run($a->id, RoomTurnSubject::NAME, (string) $room, AssistantMode::Customer);
    runCueConsumers();

    expect(array_column(Turns::outbound($a, (string) $room), 'body'))->toBe(['Kde vám kape?'])
        ->and(cuesOf($a))->toBe([])
        ->and(thinkingTurns($a))->toBe([]);
});

it('tah customer skončil předáním: podnět event k místnosti z proposal.raised, odložený o hodinu, job watcher nejde (#1200)', function () {
    $a = Companies::create('Hájek podlahy');
    runCueConsumers();
    $room = (string) Rooms::sms($a, '+420777123456', 'Kolik stojí výměna baterie?')->roomId;
    // Odpověď bez `reply_customer`: tah skončí zálohou a řemeslník dostane předání.
    FakeModel::swap([Reply::withText('Tohle předám řemeslníkovi.'), ReplyTurns::forcedFails()]);

    app(AssistantTurns::class)->run($a->id, RoomTurnSubject::NAME, $room, AssistantMode::Customer);
    runCueConsumers();
    runCueConsumers();
    $cues = cuesOf($a);

    expect(Turns::handoffs($a))->toHaveCount(1)
        ->and($cues)->toHaveCount(1)
        ->and($cues[0]->only(['subject_type', 'subject_id', 'kind', 'source_ref']))->toBe([
            'subject_type' => 'room', 'subject_id' => $room, 'kind' => CueKind::Event, 'source_ref' => lastEvent($a, 'proposal.raised')->id,
        ])
        // Předání je vlastní krok Báry z tahu zákazníka: řemeslník už má kartu, Hlídač počká (CustomerStepGuard).
        ->and($cues[0]->status)->toBe(CueStatus::Pending)
        ->and($cues[0]->batched_at)->not->toBeNull()
        ->and($cues[0]->due_at->toIso8601String())->toBe(now()->addMinutes(60)->toIso8601String())
        ->and(thinkingTurns($a))->toBe([]);
});

it('zpráva zákazníka v místnosti „mluvím jen já“: podnět vzniká', function () {
    $a = Companies::create('Hájek podlahy');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($a, (string) $first->senderPersonId);
    runCueConsumers();

    Rooms::sms($a, '+420777123456', 'A ještě ten kohoutek.');
    runCueConsumers();

    expect(cuesOf($a))->toHaveCount(1)
        ->and(cuesOf($a)[0]->subject_id)->toBe($first->roomId)
        ->and(thinkingTurns($a))->toBe([['room', $first->roomId]]);
});

it('room.message_status_changed na sent: podnět nevzniká (technický přechod)', function () {
    Outbound::registerTestModules();
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-10 09:00');
    $customer = Outbound::customer($a, 'sms');
    runCueConsumers();
    Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-10 09:02');
    runCueConsumers();
    Outbound::resetClock();

    expect(array_column(array_column(CompanyActions::events($a, 'room.message_status_changed'), 'payload'), 'status'))->toContain('sent')
        ->and(cuesOf($a))->toBe([])
        ->and(thinkingTurns($a))->toBe([]);
});

it('firma B proti ID podnětu firmy A: 404; RLS; událost bez osobních údajů', function () {
    $novak = appointmentRequestedAtNovak();
    $cue = cuesOf($novak->company)[0];
    $b = Companies::create('Novák instalace');

    expect(fn () => CompanyContext::run($b->id, fn () => AggregateLookup::find(AssistantCue::class, $cue->id)))->toThrow(ModelNotFoundException::class)
        ->and(CompanyContext::run($b->id, fn () => DB::table('assistant_cues')->count()))->toBe(0);

    $row = fn (array $over) => [
        'id' => (string) Str::uuid7(), 'subject_type' => 'room', 'subject_id' => (string) Str::uuid7(), 'kind' => 'event', 'source_ref' => (string) Str::uuid7(),
        'due_at' => now(), 'status' => 'pending', 'local_date' => '2026-11-09', ...$over,
    ];
    // Zápis mimo akci, zápis cizí firmě a sloučení do cizího podnětu databáze odmítne.
    expect(fn () => CompanyContext::run($novak->company->id, fn () => DB::table('assistant_cues')->insert($row(['company_id' => $novak->company->id]))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($b, new InsertRow('assistant_cues', $row(['company_id' => $novak->company->id]))))->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($b, new InsertRow('assistant_cues', $row(['company_id' => $b->id, 'status' => 'merged', 'merged_into' => $cue->id]))))->toThrow(QueryException::class);

    $events = CompanyActions::events($novak->company, 'assistant.cue_recorded');
    expect($events)->toHaveCount(1)
        ->and($events[0]['aggregate_id'])->toBe($cue->id)
        ->and($events[0]['payload'])->toEqual(['target_type' => 'room', 'target_id' => $cue->subject_id, 'kind' => 'event'])
        ->and(ForbiddenFields::in(new CueRecorded))->toBe([]);
});

it('tentýž zdroj je v jiné firmě jiný podnět: UNIQUE platí v rámci firmy', function () {
    [$a, $b] = Companies::two();
    $source = (string) Str::uuid7();
    $cue = new RecordCue('room', (string) Str::uuid7(), CueKind::Event, $source, '2026-11-09T09:00:00Z', '2026-11-09');

    expect(CompanyActions::run($a, $cue)->data['created'])->toBeTrue()
        ->and(CompanyActions::run($b, $cue)->data['created'])->toBeTrue()
        ->and(CompanyActions::run($a, $cue)->data['created'])->toBeFalse()
        ->and(cuesOf($a))->toHaveCount(1)
        ->and(cuesOf($b))->toHaveCount(1);
});

it('podnět z události je splatný v okamžiku události, ne o zaokrouhlení později (#1294)', function () {
    $novak = Appointments::scene();
    runCueConsumers();

    // Událost termínu dostane čas začátku transakce (`now()`), ten se přečte i s mikrosekundami.
    $at = DB::transaction(function () use ($novak): string {
        $novak->held($novak->tradesman(), Appointments::slot('2026-11-11 09:00'));

        return (string) DB::scalar("select to_char(now() at time zone 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')");
    });
    runCueConsumers();
    $cues = cuesOf($novak->company);

    expect(lastEvent($novak->company, 'appointment.requested')->occurredAt->utc()->format('Y-m-d H:i:s.u'))->toBe($at)
        ->and($cues)->toHaveCount(1)
        ->and($cues[0]->due_at->utc()->format('Y-m-d H:i:s.u'))->toBe($at);
});

it('podnět drží čas vzniku i splatnost s mikrosekundami', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-09 10:00:00.123456');
    CompanyActions::run($a, new RecordCue('room', (string) Str::uuid7(), CueKind::Event, (string) Str::uuid7(), '2026-11-09T09:00:00.654321Z', '2026-11-09'));
    Outbound::resetClock();

    $micros = fn (string $column) => (int) CompanyContext::run($a->id, fn () => DB::table('assistant_cues')->selectRaw("extract(microseconds from {$column})::int % 1000000 as micros")->value('micros'));

    expect($micros('created_at'))->toBe(123456)
        ->and($micros('updated_at'))->toBe(123456)
        ->and($micros('due_at'))->toBe(654321);
});

it('job watcher nad místností bez podnětu doběhne: tah nezačne, nezavolá model a nic nepošle', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456')->roomId;
    FakeModel::swap([]);

    (new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher))->handle(app(AssistantTurns::class));

    expect(CompanyContext::run($a->id, fn () => DB::table('assistant_turns')->where('mode', 'watcher')->count()))->toBe(0)
        ->and(Outbound::outgoing($a, $room))->toBe([]);
    Queue::assertNothingPushed();
});

it('režim watcher je v registru jako kostra: bez zdrojů a s vysokou pojistkou volání', function () {
    $mode = app(TurnModes::class)->of(AssistantMode::Watcher);

    expect($mode->sources())->toBe([])
        ->and($mode->toolCallLimit())->toBe(20)
        ->and($mode->parallelToolCalls())->toBeFalse();
});
