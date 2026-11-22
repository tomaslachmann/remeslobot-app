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
    return test()->post("/p/{$token}", [...['key' => (string) Str::uuid7(), 'step' => $step, 'appointment' => $appointmentId], ...$fields]);
}

/**
 * Skrytá pole formuláře kroku `$step` tak, jak je stránka vykreslila (`$index`-tý takový formulář).
 *
 * @return array<string, string>
 */
function portalRenderedForm(string $token, string $step, int $index = 0): array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.test()->get("/p/{$token}")->assertOk()->content());
    $form = (new DOMXPath($html))->query("//form[input[@name='step'][@value='{$step}']]")->item($index) ?? throw new LogicException("Formulář {$step} na stránce není.");
    $fields = [];
    foreach ((new DOMXPath($html))->query('.//input', $form) ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return $fields;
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

it('po uvolnění výběr času vytvoří novou žádost, dvojí odeslání se přehraje a vznikne jen jedna', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->release($scene->tradesman(), $id));
    $fields = ['key' => (string) Str::uuid7(), ...portalTime('2026-11-12 09:00')];

    portalStep($token, $id, 'pick', $fields)->assertStatus(303);
    // Druhé odeslání téhož formuláře se přehraje dřív, než se ověří živý termín, který založilo první.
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

    portalStep($token, $id, 'cancel', ['version' => $stale])->assertStatus(409)
        ->assertSee(['Potvrzeno', 'role="alert"', 'Termín se mezitím změnil'], false);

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

it('krok bez platného klíče idempotence nebo s nečitelným časem se neprovede (422)', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'cancel', ['key' => 'neni-uuid', 'version' => $scene->load($id)->version])->assertStatus(422)->assertSee('Stránka je zastaralá');
    portalStep($token, $id, 'move', ['version' => $scene->load($id)->version, 'starts_at' => 'zítra'])->assertStatus(422)->assertSee('Vybraný čas se nepodařilo přečíst');

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('dva různé kroky se stejným klíčem: druhý se neprovede a stránka se vykreslí znovu, ne 500', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $key = (string) Str::uuid7();
    $version = $scene->load($id)->version;

    portalStep($token, $id, 'move', ['key' => $key, 'version' => $version, ...portalTime('2026-11-12 09:00')])->assertStatus(303);
    portalStep($token, $id, 'move', ['key' => $key, 'version' => $version, ...portalTime('2026-11-13 09:00')])->assertStatus(422)->assertSee('Stránka je zastaralá');
    portalStep($token, $id, 'cancel', ['key' => $key, 'version' => $version])->assertStatus(422);

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(Jobs::count($scene->company, 'appointments'))->toBe(2);
});

it('z jednoho uvolněného termínu vznikne jen jedna nová žádost, i s různými klíči', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->release($scene->tradesman(), $id));

    portalStep($token, $id, 'pick', portalTime('2026-11-12 09:00'))->assertStatus(303);
    portalStep($token, $id, 'pick', portalTime('2026-11-13 09:00'))->assertStatus(422)->assertSee('K zakázce už je jiný termín');

    expect(portalJobStates($scene))->toBe(['released', 'awaiting_tradesman']);
});

it('odmítnutí akce zákazník vidí jen jako svůj text, bez pokynu pro parťáka a bez cizích termínů', function (string $local, string $shown, string $hidden) {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $scene->otherCustomer()->agreed(Appointments::slot('2026-11-12 09:00'));

    portalStep($token, $id, 'move', ['version' => $scene->load($id)->version, ...portalTime($local)])
        ->assertStatus(422)->assertSee(['role="alert"', $shown], false)->assertDontSee($hidden);

    expect(portalReschedule($scene, $id))->toBeNull();
})->with([
    'čas jiného domluveného termínu' => ['2026-11-12 09:00', 'Ten čas už není volný', 'v kalendáři'],
    'čas před lhůtou na potvrzení' => ['2026-11-10 09:00', 'Ten čas už nejde nabídnout', 'Dřívější čas domluví'],
]);

it('neznámý krok se neprovede a dá stránku neplatného odkazu', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    portalStep($token, $id, 'decline', ['version' => $scene->load($id)->version])->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('formulář odeslaný přesně tak, jak ho stránka vykreslila, krok provede', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $offered = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    test()->post("/p/{$token}", portalRenderedForm($token, 'confirm'))->assertStatus(303);
    test()->post("/p/{$token}", portalRenderedForm($token, 'move', 1))->assertStatus(303);
    $moved = portalReschedule($scene, $offered);

    expect($scene->load($offered)->state)->toBe(AppointmentState::Agreed)
        ->and($moved?->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('výběr času po uvolnění odeslaný z vykreslené stránky založí novou žádost', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->release($scene->tradesman(), $id));

    test()->post("/p/{$token}", portalRenderedForm($token, 'pick'))->assertStatus(303);

    expect(portalJobStates($scene))->toBe(['released', 'awaiting_tradesman']);
});

it('přesun ani výběr bez času se neprovedou', function (bool $released, string $step) {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $released ? $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00')) : $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    if ($released) {
        Appointments::ok($scene->release($scene->tradesman(), $id));
    }

    portalStep($token, $id, $step, ['version' => $scene->load($id)->version])->assertStatus(422)->assertSee('Vybraný čas se nepodařilo přečíst');

    expect(Jobs::count($scene->company, 'appointments'))->toBe(1);
})->with(['přesun domluveného' => [false, 'move'], 'výběr po uvolnění' => [true, 'pick']]);

it('odmítnutí s kódem, pro který text není, ukáže zákazníkovi obecný text', function () {
    $scene = Appointments::scene();
    $token = portalStepToken($scene);
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $half = Appointments::slot('2026-11-12 09:00', 30);

    portalStep($token, $id, 'move', ['version' => $scene->load($id)->version, ...IsoTimeRange::toFieldsIn($half, Timezone::fromName(Appointments::TIMEZONE))])
        ->assertStatus(422)->assertSee('Tenhle krok se nepodařil')->assertDontSee(['portal.rejection', 'trvá']);

    expect(portalReschedule($scene, $id))->toBeNull();
});
