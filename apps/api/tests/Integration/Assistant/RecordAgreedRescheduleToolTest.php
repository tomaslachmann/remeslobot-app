<?php

use App\Domain\Actions\LockedAggregate;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\EndReason;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Přesun termínu domluvený mimo aplikaci (`record_agreed_reschedule`, #1913, díl B z #1601; story #1597 UC-3): Bára ho
 * zapíše rovnou jako domluvený, bez karty, a zákazníkovi nic neodchází. Je to i cesta pro zákazníka bez kanálu, na kterou
 * odkáže `reschedule_appointment`. Který termín a čas myslí, pozná model (tady fake); kód hlídá jeho slova, stav a volno.
 * Přes šev: tah řemeslníka s fake modelem a konzumenti událostí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je
 * pondělí 9. 11. 2026 10:00, domluvený termín středa 9:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
});

/** Čtvrtek 12. 11. 2026 9:00: nový čas z věty. */
const AGREED_RESCHEDULE_PARTS = [['date' => '2026-11-12', 'from_time' => '09:00', 'to_time' => null]];

/**
 * Řemeslník napíše větu a Bára zavolá `record_agreed_reschedule` nad `$id` (`$times`krát se stejným vstupem). Vrátí
 * výsledky nástroje: text (první odstavec) a jestli je to chyba.
 *
 * @param  array<string, mixed>  $input  změny vstupu volání
 * @return list<array{0: string, 1: bool}>
 */
function agreedRescheduleTurn(mixed $test, string $id, array $input = [], int $times = 1): array
{
    $calls = array_map(fn (int $i) => Reply::withToolCall(RecordAgreedRescheduleTool::NAME, [
        'said' => 'jsme si to přehodili', 'appointment_id' => $id, 'parts' => AGREED_RESCHEDULE_PARTS, ...$input,
    ], id: "call_agreed_reschedule_{$i}"), range(1, $times));
    $model = TradesmanTurns::ask($test->scene, 'S Novákem jsme si to přehodili na čtvrtek v 9.', [...$calls, Reply::withText('Hotovo.')]);
    HoldTurns::consumers();
    Turns::drainEvents();

    return array_map(fn (array $result) => [explode("\n\n", $result[0])[0], $result[1]], ReplyTurns::results($model));
}

/** @return array{0: AppointmentState, 1: ?EndReason} stav termínu a důvod konce */
function agreedRescheduleState(mixed $test, string $id): array
{
    $appointment = $test->scene->load($id);

    return [$appointment->state, $appointment->end_reason];
}

/** Termín, který nahrazuje `$id`, nebo `null`. */
function agreedRescheduleOf(mixed $test, string $id): ?Appointment
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $id)->first());
}

/** Začíná termín `$id` v `$local` (čas firmy scény)? */
function agreedRescheduleStartsAt(mixed $test, string $id, string $local): bool
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->findOrFail($id)->startsAt()->equalTo(Appointments::at($local)));
}

/**
 * Řemeslník řekne, že termín `$id` zapsal omylem, a Bára zavolá `cancel_mistaken_appointment`. Vrátí první odstavec
 * výsledku a jestli je to chyba.
 *
 * @return array{0: string, 1: bool}
 */
function agreedRescheduleMistake(mixed $test, string $id): array
{
    BlindFake::knows($id, 'termín v novém čase z předchozího tahu testu');
    $call = Reply::withToolCall(CancelMistakenAppointmentTool::NAME, ['said' => 'zapsal omylem', 'appointment_id' => $id], id: 'call_agreed_reschedule_mistake');
    $model = TradesmanTurns::ask($test->scene, 'Ten termín jsem zapsal omylem, zruš ho.', [$call, Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    [[$result, $error]] = ReplyTurns::results($model);

    return [explode("\n\n", $result)[0], $error];
}

/** Počet odchozích zpráv firmy. */
function agreedRescheduleOutbound(mixed $test): int
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->count());
}

it('„s Novákem jsme si to přehodili na čtvrtek v 9“: termín je přesunutý jako domluvený a zákazníkovi nic neodchází', function () {
    $before = agreedRescheduleOutbound($this);

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);
    $moved = agreedRescheduleOf($this, $this->agreedId);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedRescheduleTool::RECORDED)[0])
        ->and($result)->not->toContain(RecordAgreedRescheduleTool::UNREACHABLE)
        ->and($moved?->state)->toBe(AppointmentState::Agreed)
        ->and(agreedRescheduleStartsAt($this, (string) $moved?->id, '2026-11-12 09:00'))->toBeTrue()
        ->and(agreedRescheduleState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and(agreedRescheduleOutbound($this))->toBe($before);
});

it('zákazník bez kanálu: reschedule_appointment odkáže sem, Bára přesun zapíše jako domluvený a řekne, že zákazníkovi to nenapíše', function () {
    People::unreachable($this->scene->customerId);
    $before = agreedRescheduleOutbound($this);

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect(RescheduleAppointmentTool::UNREACHABLE)->toContain(RecordAgreedRescheduleTool::NAME)
        ->and($error)->toBeFalse()
        ->and($result)->toEndWith(RecordAgreedRescheduleTool::UNREACHABLE)
        ->and(agreedRescheduleOf($this, $this->agreedId)?->state)->toBe(AppointmentState::Agreed)
        ->and(agreedRescheduleOutbound($this))->toBe($before);
});

it('nový čas obsazený domluveným termínem: odmítnuto stejnou větou jako zápis domluveného, nic se nepřesune', function () {
    $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
    HoldTurns::consumers();

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([RecordAgreedAppointmentTool::TIME_TAKEN, true])
        ->and(agreedRescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(agreedRescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});

it('nový čas drží čekající termín jiného zákazníka: odmítnuto stejnou větou jako zápis domluveného a Bára řekne čí', function () {
    $other = $this->scene->otherCustomer()->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    HoldTurns::consumers();

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', RecordAgreedAppointmentTool::COLLIDES)[0])
        ->and($result)->toContain($other)
        ->and(agreedRescheduleOf($this, $this->agreedId))->toBeNull();
});

it('nový čas, který už uplynul, jde zapsat zpětně (zakladatel 11. 12. 2026)', function () {
    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId, ['parts' => [['date' => '2026-11-09', 'from_time' => '08:00', 'to_time' => null]]]);
    $moved = agreedRescheduleOf($this, $this->agreedId);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedRescheduleTool::RECORDED)[0])
        ->and($moved?->state)->toBe(AppointmentState::Agreed)
        ->and(agreedRescheduleStartsAt($this, (string) $moved?->id, '2026-11-09 08:00'))->toBeTrue();
});

it('nabídka čekající na zákazníka: dostane nový čas a je domluvená, zákazníkovi nic neodchází', function () {
    $offered = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    BlindFake::knows($offered, 'nabídka z přípravy testu');
    HoldTurns::consumers();
    $before = agreedRescheduleOutbound($this);

    [[$result, $error]] = agreedRescheduleTurn($this, $offered);

    expect($error)->toBeFalse()
        ->and(agreedRescheduleState($this, $offered))->toBe([AppointmentState::Agreed, null])
        ->and(agreedRescheduleStartsAt($this, $offered, '2026-11-12 09:00'))->toBeTrue()
        ->and(agreedRescheduleOutbound($this))->toBe($before);
});

it('bez jeho slov z tahu se nic nepřesune', function () {
    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId, ['said' => 'přehodili jsme i pátek']);

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(agreedRescheduleOf($this, $this->agreedId))->toBeNull();
});

it('termín, který už začal: nic se nepřesune', function () {
    $this->travelTo(Appointments::at('2026-11-11 09:30'));

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([MovableAppointment::STARTED, true])
        ->and(agreedRescheduleOf($this, $this->agreedId))->toBeNull();
});

it('přesun, který už čeká na zákazníka: původní znovu nepřesune a Bára dostane id čekajícího', function () {
    $pending = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-13 09:00'))));
    HoldTurns::consumers();

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect([$result, $error])->toBe([sprintf(MovableAppointment::PENDING, $pending), true])
        ->and(agreedRescheduleState($this, $pending))->toBe([AppointmentState::AwaitingCustomer, null]);
});

it('druhé volání téhož přesunu v jedné zprávě nic dalšího nezapíše', function () {
    $results = agreedRescheduleTurn($this, $this->agreedId, times: 2);
    $moved = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $this->agreedId)->count());

    expect($results[1][1])->toBeFalse()
        ->and($results[1][0])->toStartWith(explode('%s', RecordAgreedRescheduleTool::ALREADY_RECORDED)[0])
        ->and($moved)->toBe(1);
});

it('zrušení omylem po zápisu přesunu: termín, o jehož původním zákazník ví, bez zprávy zrušit nejde (review #1929 B1)', function () {
    [[, $error]] = agreedRescheduleTurn($this, $this->agreedId);
    $moved = agreedRescheduleOf($this, $this->agreedId);

    [$result, $refused] = agreedRescheduleMistake($this, (string) $moved?->id);

    expect($error)->toBeFalse()
        ->and([$result, $refused])->toBe([CancelMistakenAppointmentTool::CUSTOMER_KNOWS, true])
        ->and(agreedRescheduleState($this, (string) $moved?->id))->toBe([AppointmentState::Agreed, null]);
});

it('zrušení omylem po zápisu přesunu: když zákazník nevěděl ani o původním termínu, zruší se bez zprávy (review #1929 B1)', function () {
    $original = Appointments::id(CompanyActions::run($this->scene->company, new RecordAgreedAppointment($this->scene->jobId, AppointmentKind::Survey, [Appointments::slot('2026-11-13 12:00')]), 'test:agreed-reschedule-outside', $this->scene->tradesman()));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($original, 'termín zapsaný mimo aplikaci z přípravy testu');
    $before = agreedRescheduleOutbound($this);

    agreedRescheduleTurn($this, $original);
    $moved = (string) agreedRescheduleOf($this, $original)?->id;
    [$result, $refused] = agreedRescheduleMistake($this, $moved);

    expect($refused)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', CancelMistakenAppointmentTool::DONE['cancelled'])[0])
        ->and(agreedRescheduleState($this, $moved)[0])->toBe(AppointmentState::Cancelled)
        ->and(agreedRescheduleOutbound($this))->toBe($before);
});

it('čekající přesun od řemeslníka: zápis na jeho id ho dá do nového času jako domluvený a původní nahradí (review #1929 S1)', function () {
    $pending = Appointments::id(Appointments::ok($this->scene->propose($this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-13 09:00'))));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($pending, 'čekající přesun z přípravy testu');
    $before = agreedRescheduleOutbound($this);

    [[$result, $error]] = agreedRescheduleTurn($this, $pending);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(explode('%s', RecordAgreedRescheduleTool::RECORDED)[0])
        ->and(agreedRescheduleState($this, $pending))->toBe([AppointmentState::Agreed, null])
        ->and(agreedRescheduleStartsAt($this, $pending, '2026-11-12 09:00'))->toBeTrue()
        ->and(agreedRescheduleState($this, $this->agreedId))->toBe([AppointmentState::Cancelled, EndReason::Superseded])
        ->and(agreedRescheduleOutbound($this))->toBe($before);
});

it('termín změněný mezi čtením a akcí: nic se nepřesune a Bára si ho přečte znovu (review #1929 S1)', function () {
    // Někdo jiný termín změní hned po tom, co ho nástroj přečetl (jiné spojení, mimo transakci tahu); zamčené čtení akce ne.
    $armed = true;
    Appointment::retrieved(function (Appointment $appointment) use (&$armed) {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $byTool = array_filter($frames, fn (array $frame) => ($frame['class'] ?? null) === RecordAgreedRescheduleTool::class && $frame['function'] === 'run');
        $locked = array_filter($frames, fn (array $frame) => ($frame['class'] ?? null) === LockedAggregate::class);
        if ($armed && $byTool !== [] && $locked === []) {
            DB::connection(Connections::OWNER)->table('appointments')->where('id', $appointment->id)->increment('version');
            $armed = false;
        }
    });

    [[$result, $error]] = agreedRescheduleTurn($this, $this->agreedId);

    expect($armed)->toBeFalse()
        ->and([$result, $error])->toBe([RecordAgreedRescheduleTool::CHANGED, true])
        ->and(agreedRescheduleOf($this, $this->agreedId))->toBeNull()
        ->and(agreedRescheduleState($this, $this->agreedId))->toBe([AppointmentState::Agreed, null]);
});
