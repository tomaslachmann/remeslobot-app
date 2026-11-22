<?php

use App\Domain\Appointments\Appointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Appointments;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Kroky s termínem ze stránky portálu (#35), šev 1: potvrdit, přesunout, zrušit a po uvolnění vybrat
 * nový čas jdou přes existující akce termínů jako aktér z odkazu. Portál nemá relaci, takže ani CSRF:
 * dvojí odeslání chytí klíč idempotence a souběžnou změnu verze z vykreslené stránky.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

/** Odkaz zakázky scény pro zákazníka, nebo pro novou kontaktní osobu zakázky. */
function portalStepToken(Appointments $scene, bool $viaContact = false): string
{
    $person = $scene->customerId;
    if ($viaContact) {
        $person = People::create($scene->company, 'Petr Výbor', '+420777000222');
        Jobs::run($scene->company, new AddJobContact($scene->jobId, $person));
    }

    return app(PortalLinks::class)->issue($scene->tradesman(), $scene->jobId, $person);
}

/** @param array<string, mixed> $fields */
function portalStep(string $token, string $appointmentId, string $step, array $fields = []): TestResponse
{
    return test()->post("/p/{$token}/appointments/{$appointmentId}/{$step}", [...['key' => (string) Str::uuid7()], ...$fields]);
}

/** @return array{starts_at: string, ends_at: string} */
function portalTime(string $local): array
{
    return IsoTimeRange::toFieldsIn(Appointments::slot($local), Timezone::fromName(Appointments::TIMEZONE));
}

/** @return list<string> stavy termínů zakázky scény od nejstaršího */
function portalJobStates(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(Appointment::ofJob($scene->jobId)->get()->map(fn (Appointment $appointment) => $appointment->state->value)->all()));
}

function portalReschedule(Appointments $scene, string $originalId): ?Appointment
{
    return CompanyContext::run($scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $originalId)->first());
}

it('příjemce odkazu potvrdí termín, který navrhl řemeslník, a stránka se vrátí', function (bool $viaContact) {
    $scene = Appointments::scene();
    $token = portalStepToken($scene, $viaContact);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'confirm', ['version' => $scene->load($id)->version])
        ->assertStatus(303)->assertRedirect("/p/{$token}");

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('přesun vytvoří novou žádost a domluvený původní platí dál', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'move', ['version' => $scene->load($id)->version, ...portalTime('2026-11-12 09:00')])->assertStatus(303);

    $moved = portalReschedule($scene, $id);
    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($moved?->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('zrušení domluveného termínu ho zruší', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'cancel', ['version' => $scene->load($id)->version])->assertStatus(303);

    expect($scene->load($id)->state)->toBe(AppointmentState::Cancelled);
});

it('po uvolnění výběr času vytvoří novou žádost, dvojí odeslání jen jednu', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->release($scene->tradesman(), $id));
    $fields = ['key' => (string) Str::uuid7(), ...portalTime('2026-11-12 09:00')];

    portalStep($token, $id, 'pick', $fields)->assertStatus(303);
    portalStep($token, $id, 'pick', $fields)->assertStatus(303);

    expect(Jobs::count($scene->company, 'appointments'))->toBe(2)
        ->and(portalJobStates($scene))->toBe(['released', 'awaiting_tradesman']);
});

it('výběr času nejde u termínu, který se neuvolnil', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'pick', portalTime('2026-11-12 09:00'))->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(Jobs::count($scene->company, 'appointments'))->toBe(1);
});

it('termín, který se mezitím změnil, nezmění: stránka se vykreslí znovu s důvodem', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $stale = $scene->load($id)->version - 1;

    portalStep($token, $id, 'cancel', ['version' => $stale])->assertStatus(409)->assertSee(['Potvrzeno', 'role="alert"'], false);

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('na termín jiné zakázky, cizí ID ani s neplatným odkazem nedosáhne', function (Closure $target) {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $other = new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková'));
    $id = $other->agreed(Appointments::slot('2026-11-11 09:00'));
    [$path, $appointment] = $target($token, $id);

    portalStep($path, $appointment, 'cancel', ['version' => $other->load($id)->version])->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect($other->load($id)->state)->toBe(AppointmentState::Agreed);
})->with([
    'termín jiné zakázky téhož zákazníka' => [fn (string $token, string $id) => [$token, $id]],
    'neplatný odkaz' => [fn (string $token, string $id) => ['neplatny-token', $id]],
    'ID, které není UUID' => [fn (string $token, string $id) => [$token, 'neni-uuid']],
]);

it('krok bez klíče idempotence se neprovede', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'cancel', ['key' => 'neni-uuid', 'version' => $scene->load($id)->version])->assertStatus(409);

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});
