<?php

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries\CollisionRetries;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CollisionTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Ztuhlý slot srážky hlídá kód (#352, část 4c): po události srážky (`appointment.requested` s `collides_with`)
 * vzniknou nad místností podnětu tři odložené podněty `timer` po 30 minutách, poslední nejpozději hodinu před lhůtou
 * podržení (`hold_expires_at`). Dva budí myšlení znovu, jen když karta řešení srážky pořád není a srážka stojí; poslední
 * myšlení nebudí a řemeslník dostane jednou oznámení, i bez povolení oblasti.
 *
 * | Stav při pokusu | Pokus |
 * |---|---|
 * | karta srážky vznikla | zahozený `collision_settled`, žádné opakování ani oznámení |
 * | srážka skončila (termín odmítnutý) | zahozený `collision_settled` |
 * | karta není, pokus 1 a 2 | myšlení ho vezme |
 * | karta není, poslední pokus | zahozený `collision_unresolved`, jedno oznámení řemeslníkovi |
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

/** @return list<AssistantCue> pokusy o kartu srážky v pořadí */
function collisionRetryCues(object $test): array
{
    return CompanyContext::run($test->a->company->id, fn () => array_values(AssistantCue::query()->where('kind', CueKind::Timer)->orderBy('due_at')->get()->all()));
}

/** Začátek myslícího tahu nad místností B v čase `$at`; vrátí ID pokusů, které tah vzal. */
function collisionRetryTake(object $test, string $at): array
{
    test()->travelTo(Appointments::at($at));
    $taken = CompanyActions::run($test->a->company, new TakeCues('room', $test->room, (string) Str::uuid7()))->data['cue_ids'];
    Turns::drainEvents();

    return array_values(array_intersect($taken, array_map(fn (AssistantCue $cue) => $cue->id, collisionRetryCues($test))));
}

/** @return list<string> oznámení o nevyřešené srážce u termínu B */
function collisionRetryNotices(object $test): array
{
    return array_values(array_filter(array_map(fn ($notice) => $notice->payload['text'], $test->b->proposals('notice')), fn (string $text) => $text === CollisionRetries::NOTICE));
}

it('po události srážky vzniknou nad místností podnětu tři odložené pokusy po 30 minutách', function () {
    $cues = collisionRetryCues($this);

    expect(array_map(fn (AssistantCue $cue) => [$cue->subject_id, $cue->status, $cue->due_at->toIso8601ZuluString()], $cues))->toBe([
        [$this->room, CueStatus::Pending, '2026-11-09T09:30:00Z'],
        [$this->room, CueStatus::Pending, '2026-11-09T10:00:00Z'],
        [$this->room, CueStatus::Pending, '2026-11-09T10:30:00Z'],
    ]);
});

it('lhůta podržení blízko: oba pokusy i oznámení se vejdou s rezervou hodiny před ni', function () {
    $c = $this->a->otherCustomer('603333444');
    $d = $this->a->otherCustomer('604444555');
    $thursday = Appointments::slot('2026-11-12 09:00');
    $earlier = $c->held($c->customer(), $thursday);
    // Podržení C z pondělí má lhůtu úterý 12:00; D podrží týž čas v úterý 10:30, takže do lhůty C zbývá hodina a půl.
    $this->travelTo(Appointments::at('2026-11-10 10:30'));
    $d->held($d->customer(), $thursday);
    Turns::drainEvents();

    // Poslední pokus nejpozději hodinu před lhůtou (11:00), pokusy se rozloží do zbylé půlhodiny.
    expect($c->load($earlier)->hold_expires_at?->toIso8601ZuluString())->toBe('2026-11-10T11:00:00Z')
        ->and(array_map(fn (AssistantCue $cue) => $cue->due_at->toIso8601ZuluString(), array_slice(collisionRetryCues($this), -3)))
        ->toBe(['2026-11-10T09:40:00Z', '2026-11-10T09:50:00Z', '2026-11-10T10:00:00Z']);
});

it('karta srážky vznikla: pokusy se zahodí, myšlení se znovu nebudí a oznámení nepřijde', function () {
    CollisionTurns::resolve($this->a->company, $this->room, ['appointment_id' => $this->first, 'other_appointment_id' => $this->second, 'reason' => 'Nováková byla první.']);

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([])
        ->and(collisionRetryTake($this, '2026-11-09 11:30'))->toBe([])
        ->and(array_map(fn (AssistantCue $cue) => [$cue->status, $cue->drop_reason], collisionRetryCues($this)))->toBe(array_fill(0, 3, [CueStatus::Dropped, CueDropReason::CollisionSettled]))
        ->and(collisionRetryNotices($this))->toBe([]);
});

it('srážka skončila: pokus se zahodí i bez karty', function () {
    Appointments::ok($this->a->decline($this->a->tradesman(), $this->first));
    Turns::drainEvents();

    expect(collisionRetryTake($this, '2026-11-09 10:30'))->toBe([])
        ->and([collisionRetryCues($this)[0]->status, collisionRetryCues($this)[0]->drop_reason])->toBe([CueStatus::Dropped, CueDropReason::CollisionSettled]);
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
        ->and([collisionRetryCues($this)[2]->status, collisionRetryCues($this)[2]->drop_reason])->toBe([CueStatus::Dropped, CueDropReason::CollisionUnresolved])
        ->and(collisionRetryNotices($this))->toBe([CollisionRetries::NOTICE]);

    collisionRetryTake($this, '2026-11-09 12:00');

    expect(collisionRetryNotices($this))->toBe([CollisionRetries::NOTICE]);
});
