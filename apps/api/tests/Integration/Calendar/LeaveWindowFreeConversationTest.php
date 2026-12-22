<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Calendar\Actions\RecordBusyTime;
use App\Domain\Calendar\Events\BusyTimeRecorded;
use App\Domain\Conversation\Kinds\AppAction\AppActionKind;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * „Nech mi volno“ z aplikace v rozhovoru (#610 nad jádrem #2196): od požadavku z mobilu po vstup dalšího tahu Báry.
 * Totéž volno zapsané Bárou nebo schválenou kartou záznam nemá, o něm Bára ví z výsledku nástroje a karty.
 */

/** Příkaz karty, který po schválení zapíše obsazený čas za řemeslníka. */
final class RecordBusyTimeTestCommand implements DeferredCommand
{
    public function name(): string
    {
        return 'test_record_busy_time';
    }

    public function validate(array $input, SubjectRef $subject): void {}

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $during = new TimeRange(Appointments::at('2026-11-13 09:00'), Appointments::at('2026-11-13 10:30'));

        return app(Actions::class)->run($actor, new RecordBusyTime($command->approvedBy, $during), $command->idempotencyKey);
    }
}

uses(CleanDatabase::class);

beforeEach(function () {
    app()->tag([RecordBusyTimeTestCommand::class], ProposalsServiceProvider::COMMANDS);
    Proposals::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($company), workerId: $user->id);
    // Nový kurzor konzumenta začíná od teď: události přípravy ho nezajímají.
    Turns::drainEvents();

    // Mobil posílá čas s libovolným posunem; tady čtvrtek 12. 11. 8–16 v Praze zapsaný v UTC.
    $this->leaveFree = fn (?string $key = null): TestResponse => $this->withToken($this->token)
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid7())
        ->postJson("/api/companies/{$company}/calendar/window/busy-time", ['starts_at' => '2026-11-12T07:00:00+00:00', 'ends_at' => '2026-11-12T15:00:00+00:00']);
    $this->recorded = fn (): StoredEvent => CompanyContext::run($company, fn () => app(EventLog::class)
        ->find((int) DB::table('domain_events')->where('type', (new BusyTimeRecorded)->name())->max('seq')));
    $this->appActions = fn (): array => array_values(array_filter(TradesmanTurns::entries($this->scene), fn (array $entry) => $entry[0] === AppActionKind::NAME));
});

afterEach(fn () => Turns::repairInserts());

it('volno zapsané ťuknutím má Bára v dalším tahu v historii i s časem v pásmu firmy; tah samo nespustí', function () {
    $entryId = ($this->leaveFree)()->assertOk()->json('busy_time_id');
    Turns::drainEvents();
    $event = ($this->recorded)();

    expect(($this->appActions)())->toEqual([[AppActionKind::NAME, ['event_id' => $event->id]]]);
    Queue::assertNotPushed(RunAssistantTurn::class);

    $model = TradesmanTurns::ask($this->scene, 'Co mám ve čtvrtek?', [Reply::withText('Volno.')]);
    $told = array_column(TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'], AppActionKind::FACTS);

    expect($told)->toEqual([[
        'done_by' => AppActionKind::DONE_BY_TRADESMAN,
        'done_at' => $event->occurredAt->setTimezone('Europe/Prague')->format(DATE_ATOM),
        'action' => 'busy_time_recorded',
        'entry_id' => $entryId,
        'starts_at' => '2026-11-12T08:00:00+01:00',
        'ends_at' => '2026-11-12T16:00:00+01:00',
    ]]);
});

it('opakovaný požadavek ani odmítnuté okno další záznam nezaloží', function () {
    $key = (string) Str::uuid7();
    ($this->leaveFree)($key)->assertOk();
    ($this->leaveFree)($key)->assertOk();
    ($this->leaveFree)()->assertUnprocessable()->assertJsonPath('code', 'window_not_free');
    Turns::drainEvents();

    expect(($this->appActions)())->toHaveCount(1);
});

it('volno zapsané Bárou z věty úkon v aplikaci není', function () {
    TradesmanTurns::ask($this->scene, 'V pátek mám doktora od devíti do půl jedenácté.', [
        Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30']),
        Reply::withText('Zapsala jsem to.'),
    ]);
    Turns::drainEvents();
    $event = ($this->recorded)();

    expect([$event->actorKind, $event->direct, $event->payload['starts_at']])->toBe(['assistant', false, '2026-11-13T09:00:00+01:00'])
        ->and(($this->appActions)())->toBe([]);
});

it('volno zapsané schválenou kartou úkon v aplikaci není', function () {
    $company = $this->scene->company;
    $card = Proposals::approval($company, Proposals::room($company), ['type' => 'test_record_busy_time', 'input' => []]);
    Turns::drainEvents();
    Proposals::answer($company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();
    $event = ($this->recorded)();

    expect([$event->actorKind, $event->direct, $event->payload['starts_at']])->toBe(['tradesman', false, '2026-11-13T09:00:00+01:00'])
        ->and(($this->appActions)())->toBe([]);
});

it('událost verze 1 čas nenese: v dávce s novou o ní typ nic neřekne', function () {
    $event = fn (string $id, int $version, array $payload) => new StoredEvent($id, 'c', 1, 'calendar.busy_time_recorded', $version, 'busy_time', 'b', 'tradesman', 'u', 'x', CarbonImmutable::now(), LocalDate::fromString('2026-11-09'), $payload, direct: true);
    $times = ['starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00'];

    expect((new BusyTimeRecorded)->toldFacts([$event('old', 1, ['membership_id' => 'm']), $event('new', 2, ['membership_id' => 'm', ...$times])]))
        ->toBe(['new' => ['action' => 'busy_time_recorded', 'entry_id' => 'b', ...$times]]);
});
