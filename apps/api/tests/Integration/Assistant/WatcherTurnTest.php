<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Starts\TurnStart;
use App\Domain\Assistant\Starts\TurnStarts;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Support\Queue\QueueWorkers;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Myslící tah z podnětů (#1093), šev 3 s fake modelem: tah `watcher` začne z čekajících podnětů
 * subjektu, nejdřív se založí tah, pak se zaberou podněty. Řádky tabulky #224 o zámku subjektu
 * a denním stropu tahů na zákazníka (#235); řádky slučování z #223 se skutečným tahem jsou v `CueMergingTest`.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** @return array{Company, string} firma a místnost, nad kterou čeká jeden podnět */
function roomWithCue(): array
{
    $company = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

    return [$company, $room];
}

/** @return list<AssistantCue> */
function watchedCues(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => array_values(AssistantCue::ofSubject('room', $room)->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** Job tahu, jak ho pustí worker v pokusu `$attempt`: pod zámkem subjektu a s falešnou frontou (návrat, smazání). */
function workerRuns(RunAssistantTurn $job, int $attempt = 1): RunAssistantTurn
{
    $fake = new FakeJob;
    $fake->attempts = $attempt;
    $job->setJob($fake);
    (new SubjectLock($job->companyId, $job->subjectType, $job->subjectId))->handle($job, fn (RunAssistantTurn $job) => $job->handle(app(AssistantTurns::class)));

    return $job;
}

/** @return list<object{kind: string, reason: string, turn_id: string}> */
function watcherTurnDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_decisions')->get(['kind', 'reason', 'turn_id'])->all());
}

it('tah watcher začne z podnětu: tah bez vstupu ze zpráv, podnět vezme a model ho dostane; zákazník nic', function () {
    [$a, $room] = roomWithCue();
    $model = FakeModel::swap([Reply::withText('Nic nového, nechám to být.')]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [$turn] = Turns::all($a);
    [$cue] = watchedCues($a, $room);

    expect([$turn->mode, $turn->trigger, $turn->state, $turn->last_input_id, $turn->after_input_id])->toBe(['watcher', 'event', 'done', null, null])
        ->and($cue->status)->toBe(CueStatus::Thought)
        ->and($cue->turn_id)->toBe($turn->id)
        ->and($model->prompts())->toHaveCount(1)
        ->and(json_decode(Turns::inputsOf($model->prompts()[0]), true))->toEqual([['source' => 'cue', 'received_at' => '2026-11-09T10:00:00+01:00', 'body' => 'event']])
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('bez čekajícího podnětu tah nezačne a model se nevolá', function () {
    $a = Companies::create('Hájek podlahy');
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    $model = FakeModel::swap([]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse()
        ->and(Turns::all($a))->toBe([])
        ->and($model->prompts())->toBe([]);
});

it('prázdné zabrání: podnět, který stráž na začátku tahu nepustí, tah nevezme a tah skončí bez modelu', function () {
    [$a, $room] = roomWithCue();
    config(['assistant.cues.subject_daily_turns' => 0]);
    $model = FakeModel::swap([]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [$turn] = Turns::all($a);
    [$cue] = watchedCues($a, $room);

    expect([$turn->state, $turn->error, $turn->model])->toBe(['done', null, null])
        ->and($model->prompts())->toBe([])
        ->and(Turns::steps($a))->toBe([])
        ->and($cue->status)->toBe(CueStatus::Pending)
        ->and($cue->turn_id)->toBeNull()
        ->and($cue->batched_at)->not->toBeNull();
});

it('pád mezi založením tahu a zabráním podnět neztratí: převzatý tah ho zabere a odpoví', function () {
    [$a, $room] = roomWithCue();
    $mode = app(TurnModes::class)->of(AssistantMode::Watcher);
    $opened = app(CueStart::class)->open($a->id, app(TurnSubjects::class)->get('room'), $room, $mode);
    FakeModel::swap([Reply::withText('Nic nového.')]);

    expect(watchedCues($a, $room)[0]->status)->toBe(CueStatus::Pending)
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [$turn] = Turns::all($a);

    expect(Turns::all($a))->toHaveCount(1)
        ->and([$turn->id, $turn->state, $turn->attempts])->toBe([$opened?->id, 'done', 1])
        ->and(watchedCues($a, $room)[0]->turn_id)->toBe($opened?->id);
});

it('pád po zabrání: převzatý tah dostane tytéž podněty, novější počká na další tah', function () {
    [$a, $room] = roomWithCue();
    $start = app(CueStart::class);
    $opened = $start->open($a->id, app(TurnSubjects::class)->get('room'), $room, app(TurnModes::class)->of(AssistantMode::Watcher));
    expect($opened)->not->toBeNull()
        ->and($start->take($opened))->toBeTrue();
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withText('Nic nového.'), Reply::withText('Ani tohle.')]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeTrue();
    [$first, $newer] = watchedCues($a, $room);

    expect(substr_count(Turns::inputsOf($model->prompts()[0]), '"source":"cue"'))->toBe(1)
        ->and($first->turn_id)->toBe($opened?->id)
        ->and($newer->status)->toBe(CueStatus::Pending);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse();
    [, $next] = Turns::all($a);

    expect(watchedCues($a, $room)[1]->turn_id)->toBe($next->id)
        ->and($model->prompts())->toHaveCount(2);
});

it('job watcher po tahu pošle další job, když čekají další podněty', function () {
    [$a, $room] = roomWithCue();
    FakeModel::swap([function (Prompt $prompt) use ($a, $room) {
        CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

        return Reply::withText('Nic nového.');
    }]);
    $before = Queue::pushed(RunAssistantTurn::class)->count();

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher))->assertNotReleased();

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->subjectId, $job->mode, $job->queue] === [$room, AssistantMode::Watcher, 'watcher']);
    expect(Queue::pushed(RunAssistantTurn::class)->count())->toBe($before + 1);
});

it('tah watcher nad subjektem, nad kterým běží tah customer: čeká na zámek subjektu, pak běží', function () {
    [$a, $room] = roomWithCue();
    $watcher = null;
    $model = FakeModel::swap([
        function (Prompt $prompt) use ($a, $room, &$watcher) {
            // Během tahu customer drží zámek subjektu jeho job; job watcher se vrátí do fronty.
            $watcher = workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher));

            return Reply::withText('Předám to.');
        },
        ReplyTurns::forcedFails(),
        Reply::withText('Nic nového.'),
    ]);

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer));

    $watcher?->assertReleased(SubjectLock::WAIT);
    expect(array_column(Turns::all($a), 'mode'))->toBe(['customer'])
        ->and(watchedCues($a, $room)[0]->status)->toBe(CueStatus::Pending);

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher))->assertNotReleased();

    expect(array_column(Turns::all($a), 'mode'))->toBe(['customer', 'watcher'])
        ->and(Turns::all($a)[1]->state)->toBe('done')
        ->and(Turns::inputsOf($model->prompts()[2]))->toContain('"source":"cue"');
});

it('tah watcher a denní strop tahů na zákazníka: myšlení se do stropu nepočítá a strop ho nezastaví', function () {
    // Strop počítá den firmy podle hodin databáze, kterými se zapisují tahy; bez posunu času testu.
    $this->travelBack();
    [$a, $room] = roomWithCue();
    foreach (range(1, DailyTurnCap::PER_DAY - 1) as $ignored) {
        Turns::finished($a, AssistantMode::Customer, $room);
    }
    $model = FakeModel::swap([Reply::withText('Nic nového.'), Reply::withText('Pořád nic.')]);

    expect(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse()
        ->and(app(DailyTurnCap::class)->reached($a->id, $room))->toBeFalse();

    Turns::finished($a, AssistantMode::Customer, $room);
    CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) now()->toDateString()));

    expect(app(DailyTurnCap::class)->reached($a->id, $room))->toBeTrue()
        ->and(Turns::run($a, $room, AssistantMode::Watcher))->toBeFalse()
        ->and($model->prompts())->toHaveCount(2)
        ->and(array_column(Turns::all($a), 'error'))->not->toContain('daily_turn_cap');
});

it('tah watcher skončí zálohou: řemeslník nedostane předání, zákazník nic a zapíše se mlčení no_decision', function (FallbackReason $reason) {
    [$a, $room] = roomWithCue();
    $start = app(CueStart::class);
    $turn = $start->open($a->id, app(TurnSubjects::class)->get('room'), $room, app(TurnModes::class)->of(AssistantMode::Watcher));
    expect($turn)->not->toBeNull()
        ->and($start->take($turn))->toBeTrue();

    expect(app(AssistantTurns::class)->abandon($a->id, 'room', $room, AssistantMode::Watcher, (string) $turn?->id, 0, $reason))->toBeFalse();
    [$ended] = Turns::all($a);

    expect($ended->state)->not->toBe('running')
        ->and(Turns::handoffs($a))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(array_map(fn (object $d) => [$d->kind, $d->reason, $d->turn_id], watcherTurnDecisions($a)))->toBe([['silent', 'no_decision', $turn?->id]]);
})->with([FallbackReason::RetriesExhausted, FallbackReason::ToolLimit]);

it('poslední pojistka u tahu watcher: tah skončí failed bez předání', function () {
    [$a, $room] = roomWithCue();
    $start = app(CueStart::class);
    $turn = $start->open($a->id, app(TurnSubjects::class)->get('room'), $room, app(TurnModes::class)->of(AssistantMode::Watcher));
    expect($turn)->not->toBeNull()
        ->and($start->take($turn))->toBeTrue();

    app(AssistantTurns::class)->lastResort($a->id, 'room', $room, AssistantMode::Watcher, (string) $turn?->id, 0, FallbackReason::RetriesExhausted);

    expect([Turns::all($a)[0]->state, Turns::all($a)[0]->error])->toBe(['failed', 'retries_exhausted'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('rozpracovaný tah jiného režimu, o který se stará jeho job, job nepřevezme ani nic nepošle: jen počká', function (AssistantMode $running, AssistantMode $job) {
    [$a, $room] = roomWithCue();
    $journal = app(TurnJournal::class);
    $event = $running === AssistantMode::Watcher;
    $orphan = $journal->start($a->id, $running, 'room', $room, null, $event ? null : (string) Str::uuid7(), 'test-1', $event ? CueStart::TRIGGER : TurnJournal::MESSAGE);
    $model = FakeModel::swap([]);
    $pushed = Queue::pushed(RunAssistantTurn::class)->count();

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, $job))->assertReleased(SubjectLock::WAIT);
    workerRuns(new RunAssistantTurn($a->id, 'room', $room, $job), attempt: 2)->assertReleased(SubjectLock::WAIT);

    expect(Queue::pushed(RunAssistantTurn::class)->count())->toBe($pushed)
        ->and(Turns::all($a))->toHaveCount(1)
        ->and([Turns::all($a)[0]->id, Turns::all($a)[0]->attempts, Turns::all($a)[0]->state])->toBe([$orphan?->id, 0, 'running'])
        ->and($model->prompts())->toBe([]);
})->with([
    'job watcher, běží tah customer' => [AssistantMode::Customer, AssistantMode::Watcher],
    'job customer, běží tah watcher' => [AssistantMode::Watcher, AssistantMode::Customer],
]);

it('tah jiného režimu, o který se jeho job déle nestará, job převezme jako dřív: odpověď nečeká na worker Hlídače', function () {
    [$a, $room] = roomWithCue();
    $orphan = app(TurnJournal::class)->start($a->id, AssistantMode::Watcher, 'room', $room, null, null, 'test-1', CueStart::TRIGGER);
    // Déle než `retry_after` a nejdelší backoff fronty `watcher`: jeho job se už nevrátí.
    CompanyContext::run($a->id, fn () => DB::table('assistant_turns')->where('id', $orphan?->id)->update(['updated_at' => now()->subHour()]));
    $model = FakeModel::swap([Reply::withText('Nic nového.')]);

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer))->assertNotReleased();

    expect(Turns::all($a))->toHaveCount(1)
        ->and([Turns::all($a)[0]->id, Turns::all($a)[0]->mode, Turns::all($a)[0]->state, Turns::all($a)[0]->attempts])->toBe([$orphan?->id, 'watcher', 'done', 1])
        ->and($model->prompts())->toHaveCount(1)
        ->and(watchedCues($a, $room)[0]->turn_id)->toBe($orphan?->id);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->mode, $job->round] === [AssistantMode::Customer, 0]);
});

it('job watcher nepřevezme tah customer, který čeká v backoffu po chybě modelu: nechá ho jeho jobu', function () {
    [$a, $room] = roomWithCue();
    $model = FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);
    expect(fn () => workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer)))->toThrow(TurnFailed::class);

    $pushed = Queue::pushed(RunAssistantTurn::class)->count();

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher))->assertReleased(SubjectLock::WAIT);

    // Žádný nový job: job `customer` v backoffu existuje a tah vezme sám; pokus se nespotřebuje.
    expect(Queue::pushed(RunAssistantTurn::class)->count())->toBe($pushed)
        ->and(Turns::all($a))->toHaveCount(1)
        ->and([Turns::all($a)[0]->mode, Turns::all($a)[0]->state, Turns::all($a)[0]->attempts])->toBe(['customer', 'running', 1])
        ->and($model->prompts())->toHaveCount(1)
        ->and(watchedCues($a, $room)[0]->status)->toBe(CueStatus::Pending);
});

it('tah z podnětů, který podněty nezabere: řetěz jobů jde po kolech se zpožděním a na stropu kol skončí', function () {
    [$a, $room] = roomWithCue();
    $cues = app(CueStart::class);
    // Zabrání trvale padá (třeba odmítnutá akce); tah skončí zálohou dřív, než podnět vezme.
    app()->instance(TurnStarts::class, new TurnStarts([new readonly class($cues) implements TurnStart
    {
        public function __construct(private CueStart $cues) {}

        public function name(): string
        {
            return $this->cues->name();
        }

        public function open(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode, ?string $untilInputId = null): ?AssistantTurn
        {
            return $this->cues->open($companyId, $subject, $subjectId, $mode, $untilInputId);
        }

        public function take(AssistantTurn $turn): bool
        {
            throw new RuntimeException('zabrání podnětů spadlo');
        }

        public function took(AssistantTurn $turn): bool
        {
            return $this->cues->took($turn);
        }

        public function waiting(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): bool
        {
            return $this->cues->waiting($companyId, $subject, $subjectId, $mode);
        }

        public function range(string $companyId, TurnSubject $subject, string $subjectId, TurnMode $mode): array
        {
            return $this->cues->range($companyId, $subject, $subjectId, $mode);
        }
    }]));
    Log::spy();
    $round = 0;
    $chain = [];

    while (count($chain) < 20) {
        Queue::fake();
        $run = new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher, $round);
        try {
            app()->call([$run, 'handle']);
        } catch (TurnFailed $e) {
            $run->failed($e);
        }
        $recover = Queue::pushed(RecoverAssistantTurn::class)->first();
        assert($recover instanceof RecoverAssistantTurn);
        Queue::fake();
        app()->call([$recover, 'handle']);
        $next = Queue::pushed(RunAssistantTurn::class)->first();

        if ($next === null) {
            break;
        }
        $chain[] = [$next->round, $next->delay];
        $round = $next->round;
    }

    expect($chain)->toBe(array_map(fn (int $r) => [$r, RecoverAssistantTurn::delayAfter($r)], range(1, RecoverAssistantTurn::ROUNDS - 1)))
        ->and(Turns::all($a))->toHaveCount(RecoverAssistantTurn::ROUNDS)
        ->and(array_column(Turns::all($a), 'state'))->not->toContain('running')
        ->and(watchedCues($a, $room)[0]->status)->toBe(CueStatus::Pending);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $text, array $context) => str_contains($text, 'strop kol') && $context['subject_id'] === $room);
});

it('plánovač nebudí podnět, který poslední tah nezabral, dokud běží jeho řetěz; nový podnět z konzumenta ano', function (TurnState $ended, bool $woken) {
    [$a, $room] = roomWithCue();
    $journal = app(TurnJournal::class);
    $turn = $journal->start($a->id, AssistantMode::Watcher, 'room', $room, null, null, 'test-1', CueStart::TRIGGER);
    $journal->finish($turn ?? throw new LogicException('tah nevznikl'), $ended, $ended === TurnState::Failed ? 'retries_exhausted' : null);
    $pushed = Queue::pushed(RunAssistantTurn::class)->count();

    $scheduled = CompanyActions::run($a, new WakeCue(watchedCues($a, $room)[0]->id));

    expect($scheduled->data['queued'] ?? null)->toBe($woken)
        ->and(Queue::pushed(RunAssistantTurn::class)->count())->toBe($pushed + ($woken ? 1 : 0))
        ->and(watchedCues($a, $room)[0]->wake_requested_at)->not->toBeNull();

    $fresh = CompanyActions::run($a, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $immediate = CompanyActions::run($a, new WakeCue((string) ($fresh->data['cue_id'] ?? ''), immediate: true));

    expect($immediate->data['queued'] ?? null)->toBeTrue();
})->with([
    'tah selhal před zabráním' => [TurnState::Failed, false],
    'prázdné zabrání (tah done)' => [TurnState::Done, true],
]);

it('tah watcher, jehož job se vrací po backoffu fronty watcher, je pořád v mezi: job customer ho nepřevezme', function () {
    [$a, $room] = roomWithCue();
    $orphan = app(TurnJournal::class)->start($a->id, AssistantMode::Watcher, 'room', $room, null, null, 'test-1', CueStart::TRIGGER);
    // Déle než `retry_after`, ale kratší než `retry_after` + nejdelší backoff fronty `watcher`.
    $age = app(QueueWorkers::class)->retryAfter() + 60;
    CompanyContext::run($a->id, fn () => DB::table('assistant_turns')->where('id', $orphan?->id)->update(['updated_at' => DB::raw("now() - make_interval(secs => {$age})")]));
    $model = FakeModel::swap([]);

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Customer))->assertReleased(SubjectLock::WAIT);

    expect([Turns::all($a)[0]->state, Turns::all($a)[0]->attempts])->toBe(['running', 0])
        ->and($model->prompts())->toBe([]);
});

it('job po tahu, který nad stropem převzetí skončil bez zabrání podnětů, pošle další kolo se zpožděním, ne kolo 0', function () {
    [$a, $room] = roomWithCue();
    $journal = app(TurnJournal::class);
    $turn = $journal->start($a->id, AssistantMode::Watcher, 'room', $room, null, null, 'test-1', CueStart::TRIGGER) ?? throw new LogicException('tah nevznikl');
    foreach (range(1, AssistantTurns::MAX_ATTEMPTS) as $ignored) {
        $journal->attempt($turn);
    }

    workerRuns(new RunAssistantTurn($a->id, 'room', $room, AssistantMode::Watcher, 2))->assertNotReleased();

    expect([Turns::all($a)[0]->state, Turns::all($a)[0]->error])->toBe(['failed', 'resume_limit']);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => [$job->mode, $job->round, $job->delay] === [AssistantMode::Watcher, 3, RecoverAssistantTurn::delayAfter(3)]);
});

it('záloha tahu watcher zapíše mlčení na den firmy, kdy tah začal, i když skončí až po půlnoci', function () {
    [$a, $room] = roomWithCue();
    $start = app(CueStart::class);
    $turn = $start->open($a->id, app(TurnSubjects::class)->get('room'), $room, app(TurnModes::class)->of(AssistantMode::Watcher)) ?? throw new LogicException('tah nevznikl');
    $this->travel(1)->days();

    app(AssistantTurns::class)->abandon($a->id, 'room', $room, AssistantMode::Watcher, $turn->id, 0, FallbackReason::RetriesExhausted);

    $day = CompanyContext::run($a->id, fn () => (string) Company::current()->timezone->localDate($turn->startedAt));
    expect(CompanyContext::run($a->id, fn () => DB::table('assistant_decisions')->where('turn_id', $turn->id)->value('local_date')))->toBe($day)
        ->and($day)->not->toBe(CompanyContext::run($a->id, fn () => (string) Company::current()->today()));
});

it('podnět jiné firmy tah nezačne, ani nad stejným subjektem', function () {
    [, $room] = roomWithCue();
    $b = Companies::create('Novák instalace');
    $model = FakeModel::swap([]);

    expect(Turns::run($b, $room, AssistantMode::Watcher))->toBeFalse()
        ->and(Turns::all($b))->toBe([])
        ->and($model->prompts())->toBe([]);
});
