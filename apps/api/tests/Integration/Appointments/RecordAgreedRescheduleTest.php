<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\RecordAgreedAppointment;
use App\Domain\Appointments\Actions\RecordAgreedReschedule;
use App\Domain\Appointments\Appointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;

/*
 * Pojistky akce {@see RecordAgreedReschedule} samotné (#1913, review #1929 L2): nástroj `record_agreed_reschedule` je
 * hlídá dřív (`MovableAppointment`), akce je ale drží i pro volajícího bez nástroje. Přes `Actions::run` (šev
 * `Appointments`). „Teď“ je pondělí 9. 11. 2026 10:00, domluvený termín středa 9:00, nový čas čtvrtek 9:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    app(EventConsumers::class)->run();
});

afterEach(fn () => Outbound::resetClock());

/** `$actor` zapíše přesun termínu `$id` na `$during` jako domluvený mimo aplikaci, s verzí, kterou termín teď má. */
function recordRescheduleFor(Appointments $scene, Actor $actor, string $id, TimeRange $during): Result
{
    return CompanyActions::run($scene->company, new RecordAgreedReschedule($id, [$during], $scene->load($id)->version), 'test:agreed-reschedule:'.Str::uuid7(), $actor);
}

/** Počet termínů, které nahrazují `$id`. */
function recordRescheduleCount(Appointments $scene, string $id): int
{
    return CompanyContext::run($scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $id)->count());
}

it('zákazník, Bára v jeho rozhovoru ani systém přesun jako domluvený nezapíšou, nic se nezmění', function (Closure $actor, string $code) {
    $result = recordRescheduleFor($this->scene, $actor($this->scene), $this->agreedId, Appointments::slot('2026-11-12 09:00'));

    expect($result->rejectionCode('unknown'))->toBe($code)
        ->and(recordRescheduleCount($this->scene, $this->agreedId))->toBe(0)
        ->and($this->scene->load($this->agreedId)->state)->toBe(AppointmentState::Agreed);
})->with([
    'zákazník (brána)' => [fn (Appointments $scene) => $scene->customer(), 'forbidden_for_customer'],
    'Bára v rozhovoru se zákazníkem (brána)' => [fn (Appointments $scene) => $scene->assistant(), 'forbidden_for_customer'],
    // Aktér, kterého brána nezastaví: pojistka `actsForUser` v akci.
    'systém' => [fn (Appointments $scene) => $scene->system(), RecordAgreedAppointment::TRADESMAN_ONLY],
]);

it('řemeslník i Bára na jeho pokyn přesun zapíšou a výsledek nese nový i původní čas', function (Closure $actor) {
    $result = recordRescheduleFor($this->scene, $actor($this->scene), $this->agreedId, Appointments::slot('2026-11-12 09:00'));

    expect($result->ok())->toBeTrue()
        ->and([$result->data['starts_unix'], $result->data['previous_starts_unix']])->toBe([Appointments::at('2026-11-12 09:00')->getTimestamp(), Appointments::at('2026-11-11 09:00')->getTimestamp()])
        ->and(recordRescheduleCount($this->scene, $this->agreedId))->toBe(1);
})->with([
    'řemeslník' => [fn (Appointments $scene) => $scene->tradesman()],
    'Bára na jeho pokyn' => [fn (Appointments $scene) => $scene->assistantFor()],
]);

it('termín, který už začal, se nepřesune: appointment_started', function () {
    Outbound::at('2026-11-11 09:30');

    $result = recordRescheduleFor($this->scene, $this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-12 09:00'));

    expect($result->rejectionCode('unknown'))->toBe(CancelForTradesman::STARTED)
        ->and(recordRescheduleCount($this->scene, $this->agreedId))->toBe(0);
});

it('nový čas drží čekající podržení jiného zákazníka: collides_with_hold i bez kontroly nástroje, nic se nepřesune', function () {
    $other = $this->scene->otherCustomer();
    $hold = $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));

    $result = recordRescheduleFor($this->scene, $this->scene->tradesman(), $this->agreedId, Appointments::slot('2026-11-12 09:30'));

    expect($result->rejectionCode('unknown'))->toBe('collides_with_hold')
        ->and($result->data['collides_with_appointment_id'] ?? null)->toBe($hold)
        ->and(recordRescheduleCount($this->scene, $this->agreedId))->toBe(0)
        ->and($this->scene->load($this->agreedId)->state)->toBe(AppointmentState::Agreed);
});
