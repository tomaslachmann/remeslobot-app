<?php

use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Appointments\Actions\ReleaseOrphanedReschedule;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Domain\Events\EventTypes;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/*
 * Pravidla termínu z review PR #185 a z rozhodnutí zakladatele k němu (#27, 3. 11. 2026):
 * srážka, přesun, uzavřená zakázka, chybějící zdroje kalendáře, práce od zákazníka, stažení
 * vlastní žádosti, lhůta nejpozději začátkem termínu, „Ještě počkat“ (stejná lhůta jako nabídka, 23. 12. 2026) a přesun se zrušeným
 * původním. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('nabídka řemeslníka, která čeká na zákazníka, není srážka s podržením stejného času', function () {
    $novak = Appointments::scene();
    $novak->held($novak->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $novak->otherCustomer()->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect(array_column(array_column($novak->events('appointment.requested'), 'payload'), 'collides_with_appointment_id'))->toBe([null, null]);
});

it('zákazník znovu navrhne čas přesunu, který překrývá jeho původní termín', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-11 09:30'))));
    Appointments::ok($scene->propose($scene->tradesman(), $moved, Appointments::slot('2026-11-12 09:00')));

    $again = $scene->propose($scene->customer(), $moved, Appointments::slot('2026-11-11 09:30'));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('u uzavřené zakázky nejde navrhnout jiný čas ani přesunout domluvený termín', function () {
    $scene = Appointments::scene();
    $pending = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
    Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Lost, 1, CloseReason::CustomerRejected)));

    expect($scene->propose($scene->tradesman(), $pending, Appointments::slot('2026-11-13 09:00'))->data['code'])->toBe('job_closed')
        ->and($scene->propose($scene->customer(), $agreed, Appointments::slot('2026-11-13 10:00'))->data['code'])->toBe('job_closed');
});

it('databáze drží nejvýš jeden čekající přesun domluveného termínu', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 09:00')));

    expect(fn () => CompanyActions::run($scene->company, new InsertRow('appointments', [
        'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id, 'job_id' => $scene->jobId, 'worker_user_id' => $scene->workerId,
        'kind' => 'survey', 'state' => 'awaiting_customer', 'proposed_by' => 'tradesman', 'hold_expires_at' => now(),
        'replaces_appointment_id' => $id, 'version' => 1,
    ])))->toThrow(QueryException::class, 'appointments_one_pending_reschedule');
});

it('bez napojených zdrojů obsazení a nepřítomností odmítne čas z kalendáře, řemeslník čas nabídne dál', function () {
    $scene = Appointments::scene();
    app()->offsetUnset(BusyTimeSource::class);

    $assistant = $scene->hold($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $customer = $scene->hold($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    expect($assistant->data['code'])->toBe('calendar_sources_missing')
        ->and($customer->data['code'])->toBe('calendar_sources_missing')
        ->and($scene->hold($scene->tradesman(), Appointments::slot('2026-11-11 09:00'))->outcome)->toBe(Outcome::Ok);
});

it('zákazník si podrží i práci na víc dní: čeká na řemeslníka', function () {
    $scene = Appointments::scene();

    $result = $scene->hold($scene->customer(), [Appointments::slot('2026-11-11 08:00', 480), Appointments::slot('2026-11-12 08:00', 480)], AppointmentKind::Work);

    expect($scene->load(Appointments::id($result))->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('zákazník stáhne vlastní čekající podržení i přesun; původní domluvený termín platí dál', function () {
    $scene = Appointments::scene();
    $hold = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $agreed = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $agreed, Appointments::slot('2026-11-13 09:00'))));

    Appointments::ok($scene->cancel($scene->customer(), $hold));
    Appointments::ok($scene->cancel($scene->customer(), $moved));

    expect($scene->load($hold)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($hold)->end_reason?->value)->toBe('withdrawn')
        ->and($scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($agreed)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->cancel($scene->tradesman(), $scene->held($scene->customer(), Appointments::slot('2026-11-16 09:00')))->data['code'])->toBe('transition_not_allowed');
});

it('lhůta končí nejpozději začátkem termínu: připomínka přijde před ním, začátkem se termín bez otázky uvolní', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-09 14:00'));
    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at('2026-11-09 14:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-09 11:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-09 14:00'));
    Appointments::timers();

    // Otázka „Ještě počkat?“ by začátkem už nic neprodloužila (review #185, N2).
    expect(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.hold_expiring', 'appointment.released'])
        ->and($scene->load($id)->end_reason?->value)->toBe('unconfirmed');
});

it('po výpadku plánovače za začátkem termínu nepřijde připomínka ani otázka, termín se uvolní', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-09 14:00'));

    $this->travelTo(Appointments::at('2026-11-09 15:00'));
    foreach (range(1, 3) as $run) {
        Appointments::timers();
    }

    expect(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.released'])
        ->and($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load($id)->timer)->toBeNull();
});

it('každý přechod automatu kromě nového času má registrovanou událost', function () {
    $types = app(EventTypes::class);

    foreach (Lifecycle::transitions() as $transition) {
        $command = $transition->command->value;
        expect($transition->event === null)->toBe($transition->command === Command::Propose, $command)
            ->and($transition->event === null || $types->named(app($transition->event)->name()) !== null)->toBeTrue($command);
    }
});

/** Termín nabídnutý řemeslníkem, na který se systém po lhůtě (úterý 12:00) zeptal „Uvolnit, nebo ještě počkat?“. */
function escalatedOffer(Appointments $scene, string $slot): string
{
    $id = $scene->held($scene->tradesman(), Appointments::slot($slot));
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();

    return $id;
}

it('„Ještě počkat“ prodlouží lhůtu jen jednou, jen řemeslník a jen po otázce', function () {
    $scene = Appointments::scene();
    $early = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    $tooEarly = $scene->extend($scene->tradesman(), $early);
    expect([$tooEarly->data['code'], $tooEarly->reason])->toBe(['extension_not_allowed', 'Lhůtu termínu jde prodloužit až po otázce, jestli termín uvolnit, nebo ještě počkat.']);

    $id = escalatedOffer($scene, '2026-11-12 09:00');
    expect($scene->extend($scene->customer(), $id)->data['code'])->toBe('transition_not_allowed');

    // Běžná lhůta od odpovědi: 12:00 dalšího pracovního dne od odpovědi (úterý 12:00 → středa 12:00).
    $result = Appointments::ok($scene->extend($scene->tradesman(), $id));
    expect(CarbonImmutable::parse($result->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue()
        ->and($scene->load($id)->timer)->toBe('release_unconfirmed')
        ->and([($second = $scene->extend($scene->tradesman(), $id))->data['code'], $second->reason])->toBe(['extension_not_allowed', 'Lhůta termínu už jednou prodloužená byla, podruhé to nejde.']);
});

it('„Ještě počkat“ má stejnou lhůtu jako nabídka, pak se termín uvolní bez druhé otázky', function (string $slot, string $answeredAt, string $deadline) {
    $scene = Appointments::releasing();
    $id = escalatedOffer($scene, $slot);
    $this->travelTo(Appointments::at($answeredAt));

    Appointments::ok($scene->extend($scene->tradesman(), $id));
    $scene->allowAppointments();
    // Nabídka téhož času ve chvíli odpovědi: jedna definice (zakladatel 23. 12. 2026: „Ano, stejná definice (Doporučeno)“).
    $offered = $scene->otherCustomer()->held($scene->tradesman(), Appointments::slot($slot));
    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at($deadline)))->toBeTrue()
        ->and($scene->load($offered)->hold_expires_at?->equalTo(Appointments::at($deadline)))->toBeTrue();

    $this->travelTo(Appointments::at($deadline)->subMinute());
    Appointments::timers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    $this->travelTo(Appointments::at($deadline));
    Appointments::timers();
    Appointments::timers();

    expect($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and(array_column(array_filter($scene->events(), fn (array $event) => $event['aggregate_id'] === $id), 'type'))->toBe(['appointment.requested', 'appointment.unconfirmed', 'appointment.hold_extended', 'appointment.released']);
})->with([
    'běžná lhůta je dřív než večer před termínem' => ['2026-11-13 09:00', '2026-11-10 12:00', '2026-11-11 12:00'],
    'strop 18:00 den předem' => ['2026-11-11 09:00', '2026-11-10 12:00', '2026-11-10 18:00'],
    'těsně před rezervou' => ['2026-11-11 09:00', '2026-11-10 15:59', '2026-11-10 18:00'],
    'rezerva nezbývá: do začátku termínu' => ['2026-11-11 09:00', '2026-11-10 16:00', '2026-11-11 09:00'],
    'rezerva nezbývá a termín je odpoledne: 12:00 dalšího pracovního dne' => ['2026-11-11 14:00', '2026-11-10 19:00', '2026-11-11 12:00'],
]);

/** Domluvené úterý 14:00, které řemeslník přesouvá na pátek 9:00: zákazník přesun do úterý 12:00 nepotvrdil a přišla otázka. */
function escalatedReschedule(Appointments $scene): string
{
    $original = $scene->agreed(Appointments::slot('2026-11-10 14:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-13 09:00'))));
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();

    return $moved;
}

it('„Ještě počkat“ u přesunu prodlouží lhůtu nejpozději do začátku původního termínu, jako u nabídky přesunu', function () {
    $scene = Appointments::scene();
    $moved = escalatedReschedule($scene);

    Appointments::ok($scene->extend($scene->tradesman(), $moved));
    expect($scene->load($moved)->hold_expires_at?->equalTo(Appointments::at('2026-11-10 14:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-10 14:00'));
    Appointments::timers();

    expect($scene->load($moved)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load((string) $scene->load($moved)->replaces_appointment_id)->state)->toBe(AppointmentState::Agreed);
});

it('„Ještě počkat“ u přesunu od začátku původního termínu nejde: není kam prodloužit', function () {
    $scene = Appointments::scene();
    $moved = escalatedReschedule($scene);
    $this->travelTo(Appointments::at('2026-11-10 14:00'));

    $late = $scene->extend($scene->tradesman(), $moved);

    expect([$late->data['code'], $late->reason])->toBe(['extension_not_allowed', 'Původní termín už začal, lhůtu na potvrzení přesunu prodloužit nejde.'])
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->load($moved)->hold_extended_at)->toBeNull();
});

it('nový čas u čekajícího přesunu má lhůtu nejpozději do začátku původního termínu a tím se uvolní', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 14:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $original, Appointments::slot('2026-11-13 09:00'))));

    Appointments::ok($scene->propose($scene->tradesman(), $moved, Appointments::slot('2026-11-13 11:00')));
    // Běžná lhůta by byla středa 12:00, původní termín ale začíná v 9:00.
    expect($scene->load($moved)->hold_expires_at?->equalTo(Appointments::at('2026-11-11 09:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-11 09:00'));
    // První běh doběhne připomínku, druhý uvolní.
    Appointments::timers();
    Appointments::timers();

    expect($scene->load($moved)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed);
});

it('přesun se zrušeným původním termínem už potvrdit nejde', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $original, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($scene->cancel($scene->customer(), $original));

    expect($scene->confirm($scene->tradesman(), $moved)->data['code'])->toBe('original_cancelled')
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('systém uvolní přesun jen se zrušeným původním a podržení jen po prohrané srážce; zákazník ne, řemeslník jen podržení, o jehož srážce rozhodl', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $original, Appointments::slot('2026-11-12 09:00'))));
    $hold = $scene->held($scene->customer(), Appointments::slot('2026-11-13 09:00'));

    expect(CompanyActions::run($scene->company, new ReleaseOrphanedReschedule($moved))->data['code'])->toBe('original_not_cancelled')
        ->and(CompanyActions::run($scene->company, new ReleaseLostHold($hold, $original))->data['code'])->toBe('collision_not_lost')
        ->and(CompanyActions::run($scene->company, new ReleaseLostHold($hold, $original), actor: $scene->customer())->data['code'])->toBe('transition_not_allowed')
        ->and(CompanyActions::run($scene->company, new ReleaseLostHold($hold, $original), actor: $scene->tradesman())->data['code'])->toBe('collision_not_lost')
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->load($hold)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('„Ještě počkat“ od začátku termínu nic neprodlouží ani neoznámí: odmítne se', function (string $answeredAt) {
    $scene = Appointments::scene();
    $id = escalatedOffer($scene, '2026-11-11 09:00');
    $this->travelTo(Appointments::at($answeredAt));

    expect([($late = $scene->extend($scene->tradesman(), $id))->data['code'], $late->reason])->toBe(['extension_not_allowed', 'Termín už začal, lhůtu prodloužit nejde.'])
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->load($id)->hold_extended_at)->toBeNull()
        ->and($scene->events('appointment.released'))->toBe([]);
})->with(['přesně na začátku' => '2026-11-11 09:00', 'půl hodiny po začátku' => '2026-11-11 09:30']);
