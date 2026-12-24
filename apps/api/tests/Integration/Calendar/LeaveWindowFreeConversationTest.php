<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanWords;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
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
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversations;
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

it('volno zapsané ťuknutím má Bára v dalším tahu vedle historie i s časem v pásmu firmy; tah samo nespustí', function () {
    $entryId = ($this->leaveFree)()->assertOk()->json('busy_time_id');
    Turns::drainEvents();
    $event = ($this->recorded)();

    expect(($this->appActions)())->toEqual([[AppActionKind::NAME, ['event_id' => $event->id]]]);
    Queue::assertNotPushed(RunAssistantTurn::class);

    $model = TradesmanTurns::ask($this->scene, 'Co mám ve čtvrtek?', [Reply::withText('Volno.')]);
    $told = TradesmanTurns::toldInApp($model->prompts()[0]->system);

    expect($told)->toEqual([[
        'done_by' => AppActionKind::DONE_BY_TRADESMAN,
        'done_at' => $event->occurredAt->setTimezone('Europe/Prague')->format(DATE_ATOM),
        'action' => 'busy_time_recorded',
        'entry_id' => $entryId,
        'starts_at' => '2026-11-12T08:00:00+01:00',
        'ends_at' => '2026-11-12T16:00:00+01:00',
        'affects' => ['days' => ['2026-11-12']],
    ]]);
});

it('dny, kterých se volno z aplikace týká, nese poslední vstup tahu před svými poli, jednou a dokud je úkon v historii', function () {
    $busy = fn (string $from, string $to) => $this->withToken($this->token)->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson("/api/companies/{$this->scene->company->id}/calendar/window/busy-time", ['starts_at' => $from, 'ends_at' => $to])->assertOk();
    $inputs = fn (FakeModel $model): array => json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    // Bez úkonu vstup nic nenese.
    expect($inputs(TradesmanTurns::ask($this->scene, 'Kdy mám volno?', [Reply::withText('Ve čtvrtek.')]))[0])->not->toHaveKey('tradesman_in_app_affects');

    ($this->leaveFree)()->assertOk();
    $busy('2026-11-13T08:00:00+01:00', '2026-11-13T10:00:00+01:00');
    $busy('2026-11-13T10:00:00+01:00', '2026-11-13T12:00:00+01:00');
    Turns::drainEvents();

    // Dvě zprávy v jednom tahu: údaj je jen u poslední a jako její první pole.
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Co mám ve čtvrtek?']);
    $both = $inputs(TradesmanTurns::ask($this->scene, 'A v pátek?', [Reply::withText('Obsazeno.')]));

    expect($both)->toHaveCount(2)
        ->and($both[0])->not->toHaveKey('tradesman_in_app_affects')
        ->and(array_key_first($both[1]))->toBe('tradesman_in_app_affects')
        ->and($both[1]['tradesman_in_app_affects'])->toBe(['days' => ['2026-11-12', '2026-11-13']])
        ->and($both[1]['body'])->toBe('A v pátek?');

    // Po Bářině odpovědi údaj nemizí: starší věta o tom dni je v historii dál.
    expect($inputs(TradesmanTurns::ask($this->scene, 'A ten čtvrtek?', [Reply::withText('Obsazeno.')]))[0]['tradesman_in_app_affects'])
        ->toBe(['days' => ['2026-11-12', '2026-11-13']]);
});

it('obal vstupů pro model tahu je přesně tenhle JSON: údaj první u posledního vstupu, ostatní pole beze změny', function () {
    ($this->leaveFree)()->assertOk();
    Turns::drainEvents();
    $first = Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Co mám ve čtvrtek?'])->data['entry_id'];
    $model = TradesmanTurns::ask($this->scene, 'A v pátek?', [Reply::withText('Volno.')]);
    $last = TradesmanTurns::lastSaid($this->scene);

    expect(Turns::inputsOf($model->prompts()[0]))->toBe(
        '[{"id":"'.$first.'","source":"app","received_at":"2026-11-09T10:00:00+01:00","body":"Co mám ve čtvrtek?"},'
        .'{"tradesman_in_app_affects":{"days":["2026-11-12"]},"id":"'.$last.'","source":"app","received_at":"2026-11-09T10:00:00+01:00","body":"A v pátek?"}]',
    );
});

it('dotčené dny dostane jen model tahu: věta o změnách ani kontrola odpovědi je u jeho zprávy nemají', function () {
    ($this->leaveFree)()->assertOk();
    Turns::drainEvents();
    $asked = TradesmanTurns::ask($this->scene, 'Co mám ve čtvrtek?', [Reply::withText('Obsazeno.')]);
    $company = $this->scene->company;
    $model = FakeModel::swap([ChangeSentences::reply('Ve čtvrtek máš obsazeno.')]);
    ChangeSentences::prepare($company->id, $this->scene->workerId);
    $turn = Turns::first($company);
    $inputs = CompanyContext::run($company->id, fn () => app(ConversationTurnSubject::class)->inputs($turn->subjectId, [], $turn->afterInputId, $turn->lastInputId, resume: true));
    $message = ['source' => 'app', 'received_at' => '2026-11-09T10:00:00+01:00', 'body' => 'Co mám ve čtvrtek?'];

    expect(Turns::inputsOf($asked->prompts()[0]))->toContain('tradesman_in_app_affects')
        ->and(ChangeSentences::data(ChangeSentences::prompts($model)[0])['tradesman_messages'])->toBe([$message])
        ->and(app(TradesmanWords::class)->of($turn, $inputs)['tradesman_said'])->toBe([['id' => $turn->lastInputId, ...$message]]);
});

it('volno zapsané až za běhu tahu nese vstup dobraný po něm; seznam za historií ze začátku tahu ho ještě nemá', function () {
    $model = TradesmanTurns::ask($this->scene, 'V pátek mám doktora od devíti do půl jedenácté.', [
        function (): Reply {
            ($this->leaveFree)()->assertOk();
            Turns::drainEvents();
            Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'A co ten čtvrtek?']);

            return Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30']);
        },
        Reply::withText('Ve čtvrtek máš obsazeno.'),
    ]);
    $second = $model->prompts()[1];
    $block = $second->messages[array_key_last($second->messages)]->content[0];
    $arrived = json_decode($block instanceof Text ? $block->text : '', true, flags: JSON_THROW_ON_ERROR);

    expect(Turns::inputsOf($second))->not->toContain('tradesman_in_app_affects')
        ->and(array_column($arrived, 'body'))->toBe(['A co ten čtvrtek?'])
        ->and($arrived[0]['tradesman_in_app_affects'])->toBe(['days' => ['2026-11-12']])
        ->and(TradesmanTurns::toldInApp($second->system))->toBe([]);
});

it('volno zapsané mezi dvěma zprávami jednoho tahu tah nedostane, ani v seznamu, ani u vstupu; další tah obojí', function () {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Co mám ve čtvrtek?']);
    ($this->leaveFree)()->assertOk();
    Turns::drainEvents();
    $now = TradesmanTurns::ask($this->scene, 'A v pátek?', [Reply::withText('Volno.')])->prompts()[0];
    $next = TradesmanTurns::ask($this->scene, 'A ten čtvrtek?', [Reply::withText('Obsazeno.')])->prompts()[0];

    expect(json_decode(Turns::inputsOf($now), true, flags: JSON_THROW_ON_ERROR))->toHaveCount(2)
        ->and(Turns::inputsOf($now))->not->toContain('tradesman_in_app_affects')
        ->and(TradesmanTurns::toldInApp($now->system))->toBe([])
        ->and(Turns::inputsOf($next))->toContain('"tradesman_in_app_affects":{"days":["2026-11-12"]}')
        ->and(TradesmanTurns::toldInApp($next->system))->toHaveCount(1);
});

it('dotčené dny: přes půlnoc oba, konec o půlnoci další den nezabírá, dlouhé obsazení jen prvních čtrnáct', function (string $from, string $to, array $days) {
    $event = new StoredEvent('e', 'c', 1, 'calendar.busy_time_recorded', 2, 'busy_time', 'b', 'tradesman', 'u', 'x', CarbonImmutable::now(), LocalDate::fromString('2026-11-09'), ['membership_id' => 'm', 'starts_at' => $from, 'ends_at' => $to], direct: true);

    expect((new BusyTimeRecorded)->toldFacts([$event])['e']['affects'])->toBe(['days' => $days]);
})->with([
    'přes půlnoc' => ['2026-11-12T22:00:00+01:00', '2026-11-13T02:00:00+01:00', ['2026-11-12', '2026-11-13']],
    'do půlnoci' => ['2026-11-12T08:00:00+01:00', '2026-11-13T00:00:00+01:00', ['2026-11-12']],
    'den podle posunu v události' => ['2026-11-12T23:30:00+00:00', '2026-11-12T23:45:00+00:00', ['2026-11-12']],
    'tři týdny' => ['2026-11-02T08:00:00+01:00', '2026-11-22T16:00:00+01:00', array_map(fn (int $day) => sprintf('2026-11-%02d', $day), range(2, 15))],
]);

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
        Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'customer_named' => false, 'date' => '2026-11-13', 'all_day' => false, 'from_time' => '09:00', 'to_time' => '10:30']),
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
        ->toBe(['new' => ['action' => 'busy_time_recorded', 'entry_id' => 'b', ...$times, 'affects' => ['days' => ['2026-11-12']]]]);
});
