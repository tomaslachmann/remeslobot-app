<?php

use App\Domain\Actions\Outcome;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use Carbon\CarbonImmutable;
use Tests\Support\Appointments;

/*
 * Tabulka testů termínu, jak ji schválil zakladatel 3. 11. 2026 (#27). Každý řádek je jeden
 * test přes šev doménových akcí (`Actions::run` přes `Appointments`). Řádky, jejichž výsledek
 * je až otázka, oznámení nebo zpráva z logu, ověřuje `tests/Integration/Appointments`.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('parťák podrží zaměření ve volném čase: čeká na řemeslníka do 12:00 dalšího pracovního dne', function () {
    $scene = Appointments::scene();

    $result = $scene->hold($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $appointment = $scene->load(Appointments::id($result));

    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($appointment->hold_expires_at?->equalTo(Appointments::at('2026-11-10 12:00')))->toBeTrue()
        ->and(CarbonImmutable::parse($result->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 12:00')))->toBeTrue();
});

// Tento řádek #27 nahrazuje rozhodnutí zakladatele z 5. 11. 2026 (#444).
it('parťák podrží práci ve volném čase: čeká na potvrzení řemeslníka', function () {
    $scene = Appointments::scene();

    $result = $scene->hold($scene->assistant(), Appointments::slot('2026-11-11 09:00'), AppointmentKind::Work);

    $appointment = $scene->load(Appointments::id($result));

    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($appointment->hold_expires_at?->equalTo(Appointments::at('2026-11-10 12:00')))->toBeTrue()
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested']);
});

it('parťák nepotvrdí termín čekající na řemeslníka: odmítnuto pevnou hranicí', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect($scene->confirm($scene->assistant(), $id)->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('řemeslník potvrdí termín čekající na něj: domluvený', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->confirm($scene->tradesman(), $id));

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.agreed']);
});

it('řemeslník navrhne jiný čas termínu čekajícího na něj: čeká na zákazníka', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 07:00', 90)));
    $appointment = $scene->load($id);

    expect($appointment->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($appointment->version)->toBe(2);
});

it('zákazník přes odkaz potvrdí termín čekající na něj: domluvený', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->confirm($scene->customer(), $id));

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('systém po lhůtě uvolní termín čekající na řemeslníka', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    Appointments::timers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);

    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('expired')
        ->and(array_column($scene->events('appointment.released'), 'payload'))->toBe([['job_id' => $scene->jobId, 'reason' => 'expired']]);
});

it('podržení času, který se překrývá s domluveným, odmítne databáze', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = $scene->otherCustomer()->hold($scene->tradesman(), Appointments::slot('2026-11-11 09:30'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('time_taken')
        ->and($scene->events('appointment.requested'))->toHaveCount(1);
});

it('řemeslník zruší domluvený termín', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->cancel($scene->tradesman(), $id));

    expect($scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->load($id)->end_reason?->value)->toBe('cancelled');
});

it('parťák v pátek 19:00 podrží zaměření: lhůta je pondělí 12:00, svátek se přeskočí', function (string $now, string $deadline) {
    $this->travelTo(Appointments::at($now));
    $scene = Appointments::scene();

    $id = $scene->held($scene->assistant(), Appointments::slot('2027-04-07 09:00'));

    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at($deadline)))->toBeTrue();
})->with([
    'obyčejný víkend' => ['2027-03-19 19:00', '2027-03-22 12:00'],
    'Velký pátek a Velikonoční pondělí' => ['2027-03-26 19:00', '2027-03-30 12:00'],
]);

it('parťák v pondělí 20:00 nepodrží úterý 9:00: do večera před termínem se nestihne ověřit, nabízí se až od středy', function () {
    $this->travelTo(Appointments::at('2026-11-09 20:00'));
    $scene = Appointments::scene();

    $result = $scene->hold($scene->assistant(), Appointments::slot('2026-11-10 09:00'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('before_hold_deadline')
        ->and($result->reason)->toContain('nestihne ověřit')
        ->and(CarbonImmutable::parse($result->data['earliest_start'])->equalTo(Appointments::at('2026-11-11 00:00')))->toBeTrue();
});

it('druhé podržení stejného času vznikne a událost nese srážku s prvním', function () {
    $scene = Appointments::scene();
    $first = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $second = $scene->otherCustomer()->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect($scene->load($second)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(array_column(array_column($scene->events('appointment.requested'), 'payload'), 'collides_with_appointment_id'))->toBe([null, $first]);
});

it('zákazník přes odkaz zruší domluvený termín', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->cancel($scene->customer(), $id));

    expect($scene->load($id)->state)->toBe(AppointmentState::Cancelled);
});

it('zákazník přes odkaz přesune domluvený termín: nová žádost čeká na řemeslníka, původní zůstává domluvený', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $result = Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-11 09:30')));

    expect($result->data['replaces_appointment_id'])->toBe($id)
        ->and($scene->load(Appointments::id($result))->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('řemeslník přesune domluvený termín: původní platí, dokud zákazník nový čas nepotvrdí', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-11 09:30'))));
    expect($scene->load($moved)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed);

    Appointments::ok($scene->confirm($scene->customer(), $moved));

    expect($scene->load($moved)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->load($id)->end_reason?->value)->toBe('superseded')
        ->and(array_column($scene->events('appointment.agreed'), 'payload')[1])->toBe(['job_id' => $scene->jobId, 'agreed_outside_app' => false, 'superseded_appointment_id' => $id]);
});

it('systém zákazníkovi, který nepotvrdil, připomene termín jednou, v 9:00 dne lhůty', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 08:59'));
    Appointments::timers();
    expect($scene->events('appointment.hold_expiring'))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-10 11:59'));
    Appointments::timers();

    expect($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and($scene->load($id)->reminded_at?->equalTo(Appointments::at('2026-11-10 09:00')))->toBeTrue();
});

it('systém po lhůtě termín čekající na zákazníka neuvolní, jen se jednou zeptá řemeslníka', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-11 08:00'));
    Appointments::timers();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.hold_expiring', 'appointment.unconfirmed']);
});
