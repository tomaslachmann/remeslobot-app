<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\ReducedMode\Reasons\TrialEnd\TrialEndReason;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CollisionTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Subscriptions;

/*
 * Ztuhlý slot srážky hlídá kód (#352, část 4c): po události srážky (`appointment.requested` s `collides_with`)
 * vzniknou nad místností podnětu odložené podněty `timer`: dva pokusy myšlení a závěrečná kontrola, v okně do lhůty
 * podržení (`hold_expires_at`) mínus dvě hodiny. Pokus budí myšlení, jen když srážka stojí a karta k ní není; závěrečná
 * kontrola myšlení nebudí a řemeslník dostane jednou oznámení, i bez povolení oblasti.
 *
 * | Stav při pokusu | Pokus |
 * |---|---|
 * | karta srážky čeká | zahozený `collision_settled`, žádné opakování ani oznámení |
 * | řemeslník s kartou souhlasil, řešení ještě neproběhlo | zahozený `collision_settled` |
 * | karta stažená nebo odmítnutá | myšlení ho vezme |
 * | srážka skončila (termín odmítnutý) | zahozený `collision_settled` |
 * | termín dostal nový čas a srážka trvá | stará řada `collision_settled`, nová řada a jedno oznámení |
 * | karta není, pokus 1 a 2 | myšlení ho vezme |
 * | srážka vznikne ve 23:00 (#2472) | myšlení ji vezme v 6:00 a čas pokusů běží až od rána |
 * | závěrečná kontrola vyjde na noc | v noci nic, oznámení přijde jednou v 6:00 |
 * | karta není, závěrečná kontrola | `collision_unresolved` i v úsporném režimu, nad stropem a bez tahu, jedno oznámení |
 *
 * Zákaznice A podrží středu 11. 11. 9:00, zákazník B pak týž čas. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer('602111222');
    // Konzumenti od teď začínají až po prvním běhu.
    Turns::drainEvents();
    $this->first = $this->a->held($this->a->customer(), Appointments::slot('2026-11-11 09:00'));
    $this->second = $this->b->held($this->b->customer(), Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();
    $this->room = HoldTurns::room($this->b);
});

const COLLISION_NOTICE = 'Dva čekající termíny se kryjí a čekají na tvoje rozhodnutí. Když nerozhodneš, podržení se v úterý 10. listopadu ve 12:00 uvolní.';

/** @return list<AssistantCue> pokusy o kartu srážky v pořadí */
function collisionRetryCues(object $test): array
{
    return CompanyContext::run($test->a->company->id, fn () => array_values(AssistantCue::query()->where('kind', CueKind::Timer)->orderBy('due_at')->orderBy('source_ref')->get()->all()));
}

/** @return list<array{CueStatus, ?CueDropReason}> */
function collisionRetryStates(object $test): array
{
    return array_map(fn (AssistantCue $cue) => [$cue->status, $cue->drop_reason], collisionRetryCues($test));
}

/** Začátek myslícího tahu nad místností `$room` (výchozí B) v čase `$at`; vrátí ID pokusů, které tah vzal. */
function collisionRetryTake(object $test, string $at, ?string $room = null): array
{
    test()->travelTo(Appointments::at($at));
    $taken = CompanyActions::run($test->a->company, new TakeCues('room', $room ?? $test->room, (string) Str::uuid7()))->data['cue_ids'];
    Turns::drainEvents();

    return array_values(array_intersect($taken, array_map(fn (AssistantCue $cue) => $cue->id, collisionRetryCues($test))));
}

/** @return list<string> oznámení o srážce u termínu scény `$scene` (výchozí B) */
function collisionRetryNotices(object $test, ?Appointments $scene = null): array
{
    return array_values(array_filter(array_map(fn ($notice) => $notice->payload['text'], ($scene ?? $test->b)->proposals('notice')), fn (string $text) => str_starts_with($text, 'Dva čekající termíny se kryjí')));
}

it('po události srážky vzniknou nad místností podnětu tři odložené pokusy po 30 minutách', function () {
    $cues = collisionRetryCues($this);

    expect(array_map(fn (AssistantCue $cue) => [$cue->subject_id, $cue->status, $cue->due_at->toIso8601ZuluString()], $cues))->toBe([
        [$this->room, CueStatus::Pending, '2026-11-09T09:30:00Z'],
        [$this->room, CueStatus::Pending, '2026-11-09T10:00:00Z'],
        [$this->room, CueStatus::Pending, '2026-11-09T10:30:00Z'],
    ]);
});

/** Srážka C a D na čtvrtek: C podrží v pondělí (lhůta úterý 12:00), D týž čas v úterý v `$at`. Vrátí scénu D. */
function collisionNearDeadline(object $test, string $at): Appointments
{
    $c = $test->a->otherCustomer('603333444');
    $d = $test->a->otherCustomer('604444555');
    $thursday = Appointments::slot('2026-11-12 09:00');
    $c->held($c->customer(), $thursday);
    test()->travelTo(Appointments::at($at));
    $d->held($d->customer(), $thursday);
    Turns::drainEvents();

    return $d;
}

it('lhůta podržení blízko: oba pokusy i závěrečná kontrola se vejdou s rezervou dvou hodin před ni', function () {
    collisionNearDeadline($this, '2026-11-10 08:45');

    // Okno do 10:00 (lhůta 12:00 mínus dvě hodiny) má 75 minut, pokusy se do něj rozloží po 25.
    expect(array_map(fn (AssistantCue $cue) => $cue->due_at->toIso8601ZuluString(), array_slice(collisionRetryCues($this), -3)))
        ->toBe(['2026-11-10T08:10:00Z', '2026-11-10T08:35:00Z', '2026-11-10T09:00:00Z']);
});

it('lhůta blíž než rezerva: jen závěrečná kontrola po prvním tahu myšlení, pak jedno oznámení', function () {
    $d = collisionNearDeadline($this, '2026-11-10 10:30');
    $room = HoldTurns::room($d);
    $last = collisionRetryCues($this)[3];

    // Tah, který budí událost srážky, kontrolu nevezme ani nezahodí; přijde za pět minut.
    expect(count(collisionRetryCues($this)))->toBe(4)
        ->and($last->due_at->toIso8601ZuluString())->toBe('2026-11-10T09:35:00Z')
        ->and(collisionRetryTake($this, '2026-11-10 10:30', $room))->toBe([])
        ->and(collisionRetryNotices($this, $d))->toBe([]);

    collisionRetryTake($this, '2026-11-10 10:35', $room);

    expect(collisionRetryStates($this)[3])->toBe([CueStatus::Dropped, CueDropReason::CollisionUnresolved])
        ->and(collisionRetryNotices($this, $d))->toBe([COLLISION_NOTICE]);
});

it('srážka z noci: pokusy i závěrečná kontrola běží až od rána, kdy ji myšlení vezme', function () {
    collisionNearDeadline($this, '2026-11-09 23:00');

    expect(array_map(fn (AssistantCue $cue) => $cue->due_at->toIso8601ZuluString(), array_slice(collisionRetryCues($this), -3)))
        ->toBe(['2026-11-10T05:30:00Z', '2026-11-10T06:00:00Z', '2026-11-10T06:30:00Z']);
});

it('závěrečná kontrola vyjde na noc: řemeslník dostane oznámení až ráno a jednou', function () {
    // Pokusy ve 21:45, 22:15 a 22:45.
    $d = collisionNearDeadline($this, '2026-11-09 21:15');
    $room = HoldTurns::room($d);
    foreach (['2026-11-09 21:45', '2026-11-09 22:15', '2026-11-09 22:45', '2026-11-10 05:59'] as $at) {
        collisionRetryTake($this, $at, $room);
        expect(collisionRetryNotices($this, $d))->toBe([]);
    }

    collisionRetryTake($this, '2026-11-10 06:00', $room);
    collisionRetryTake($this, '2026-11-10 06:30', $room);

    expect(collisionRetryNotices($this, $d))->toBe([COLLISION_NOTICE]);
});

it('karta srážky čeká: pokusy se zahodí, myšlení se znovu nebudí a oznámení nepřijde', function () {
    CollisionTurns::resolve($this->a->company, $this->room, ['appointment_id' => $this->first, 'other_appointment_id' => $this->second, 'reason' => 'Nováková byla první.']);

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([])
        ->and(collisionRetryTake($this, '2026-11-09 11:30'))->toBe([])
        ->and(collisionRetryStates($this))->toBe(array_fill(0, 3, [CueStatus::Dropped, CueDropReason::CollisionSettled]))
        ->and(collisionRetryNotices($this))->toBe([]);
});

it('souhlas s kartou, kterou exekutor ještě neprovedl: srážka je rozhodnutá a pokus se zahodí', function () {
    CollisionTurns::resolve($this->a->company, $this->room, ['appointment_id' => $this->first, 'other_appointment_id' => $this->second, 'reason' => 'Nováková byla první.']);
    $card = CollisionTurns::cards($this->a->company)[0];
    // Bez doběhnutí logu: řešení provede až konzument (exekutor), srážka zatím stojí.
    expect(Proposals::answer($this->a->company, $this->a->workerId, $card->id, ['option' => 'accept'])->outcome)->toBe(Outcome::Ok);
    $this->travelTo(Appointments::at('2026-11-09 10:30'));

    $taken = CompanyActions::run($this->a->company, new TakeCues('room', $this->room, (string) Str::uuid7()))->data['cue_ids'];

    expect($taken)->not->toContain(collisionRetryCues($this)[0]->id)
        ->and(collisionRetryStates($this)[0])->toBe([CueStatus::Dropped, CueDropReason::CollisionSettled])
        ->and(Proposals::load($this->a->company, $card->id)->settled_at)->toBeNull();
});

it('karta stažená nebo odmítnutá srážku neřeší: pokus vezme myšlení', function (Closure $end) {
    CollisionTurns::resolve($this->a->company, $this->room, ['appointment_id' => $this->first, 'other_appointment_id' => $this->second, 'reason' => 'Nováková byla první.']);
    $end($this, CollisionTurns::cards($this->a->company)[0]->id);
    Turns::drainEvents();

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([collisionRetryCues($this)[0]->id]);
})->with([
    'stažená' => [fn (object $test, string $card) => app(DomainProposals::class)->withdraw(Actor::assistant($test->a->company->id), $card, 'withdraw:test')],
    'odmítnutá' => [fn (object $test, string $card) => Proposals::answer($test->a->company, $test->a->workerId, $card, ['option' => 'decline'])],
]);

it('srážka skončila: pokus se zahodí i bez karty', function () {
    Appointments::ok($this->a->decline($this->a->tradesman(), $this->first));
    Turns::drainEvents();

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([])
        ->and(collisionRetryStates($this)[0])->toBe([CueStatus::Dropped, CueDropReason::CollisionSettled]);
});

it('termín dostal nový čas a srážka trvá: stará řada skončí, nová dá jedno oznámení', function () {
    Appointments::ok($this->b->propose($this->b->tradesman(), $this->second, Appointments::slot('2026-11-11 09:30')));
    Turns::drainEvents();

    foreach (['2026-11-09 10:30', '2026-11-09 11:00', '2026-11-09 11:30', '2026-11-09 12:00'] as $at) {
        collisionRetryTake($this, $at);
    }

    expect(collisionRetryCues($this))->toHaveCount(6)
        ->and(array_count_values(array_map(fn (array $state) => $state[1]?->value ?? $state[0]->value, collisionRetryStates($this))))
        ->toEqualCanonicalizing(['collision_settled' => 3, 'thought' => 2, 'collision_unresolved' => 1])
        ->and(collisionRetryNotices($this))->toBe([COLLISION_NOTICE]);
});

it('karta nevznikla: první i druhý pokus vezme myšlení', function () {
    [$one, $two] = collisionRetryCues($this);

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([$one->id])
        ->and(collisionRetryTake($this, '2026-11-09 11:00'))->toBe([$two->id])
        ->and(collisionRetryNotices($this))->toBe([]);
});

it('po vyčerpání pokusů bez karty dostane řemeslník jednou oznámení a myšlení se už nebudí', function () {
    collisionRetryTake($this, '2026-11-09 10:30');
    collisionRetryTake($this, '2026-11-09 11:00');

    expect(collisionRetryTake($this, '2026-11-09 11:30'))->toBe([])
        ->and(collisionRetryStates($this)[2])->toBe([CueStatus::Dropped, CueDropReason::CollisionUnresolved])
        ->and(collisionRetryNotices($this))->toBe([COLLISION_NOTICE]);

    collisionRetryTake($this, '2026-11-09 12:00');

    expect(collisionRetryNotices($this))->toBe([COLLISION_NOTICE]);
});

it('pořadí stráží: závěrečná kontrola v úsporném režimu i nad tvrdým stropem dá oznámení', function (Closure $limit) {
    collisionRetryTake($this, '2026-11-09 10:30');
    collisionRetryTake($this, '2026-11-09 11:00');
    $limit($this);

    collisionRetryTake($this, '2026-11-09 11:30');

    expect(collisionRetryStates($this)[2])->toBe([CueStatus::Dropped, CueDropReason::CollisionUnresolved])
        ->and(collisionRetryNotices($this))->toBe([COLLISION_NOTICE]);
})->with([
    'úsporný režim' => [function (object $test) {
        Subscriptions::payments();
        CompanyActions::run($test->a->company, SwitchReducedMode::enter(TrialEndReason::NAME));
    }],
    'tvrdý strop' => [fn () => app()->instance(SpendingCap::class, new class implements SpendingCap
    {
        public function state(string $companyId): SpendingCapState
        {
            return SpendingCapState::Hard;
        }
    })],
]);

it('závěrečnou kontrolu vyhodnotí plánovač bez tahu, i když běží obnova selhaného tahu', function (bool $failedTurn) {
    if ($failedTurn) {
        $turn = app(TurnJournal::class)->start($this->a->company->id, AssistantMode::Watcher, 'room', $this->room, null, null, 'test-1', CueStart::TRIGGER)
            ?? throw new LogicException('tah nevznikl');
        app(TurnJournal::class)->finish($turn, TurnState::Failed, 'retries_exhausted');
    }
    Queue::fake([RunAssistantTurn::class, RecoverAssistantTurn::class]);
    $this->travelTo(Appointments::at('2026-11-09 11:30'));

    $this->artisan('assistant:cues')->assertSuccessful();
    Turns::drainEvents();

    expect(collisionRetryStates($this)[2])->toBe([CueStatus::Dropped, CueDropReason::CollisionUnresolved])
        ->and(collisionRetryNotices($this))->toBe([COLLISION_NOTICE])
        // Pokusy 1 a 2 vezme tah, jen když neběží obnova; závěrečná kontrola tah nepotřebuje.
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectId === $this->room)->isNotEmpty())->toBe(! $failedTurn);
})->with(['bez selhaného tahu' => false, 'během obnovy selhaného tahu' => true]);
