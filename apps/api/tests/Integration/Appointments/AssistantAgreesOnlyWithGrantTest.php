<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use Tests\Support\Appointments;
use Tests\Support\Appointments\AgreeForTradesman;
use Tests\Support\CleanDatabase;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Tabulka testů hranice „Bára termín bez povolení nedomluví“ (#753), jak ji schválil zakladatel
 * 14. 11. 2026 („Schvaluju (Recommended)“), a test hypotetické další cesty do domluveného. Každý
 * řádek jde přes `Actions::run` (šev `Appointments`). Srážku nese událost a řešení navrhne myšlení (#352,
 * část 4a); konzumenti logu běží, proto bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('Bára u zákazníka podrží bez povolení oblasti: termín čeká na řemeslníka, nikdy není domluvený', function (Closure $assistant) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $hold = Appointments::ok($scene->hold($assistant($scene), Appointments::slot('2026-11-11 09:00')));

    expect($hold->data['state'])->toBe('awaiting_tradesman')
        ->and($scene->load(Appointments::id($hold))->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->events('appointment.agreed'))->toBe([]);
})->with([
    'pod stropem brány' => [fn (Appointments $s) => GateCeiling::under($s->assistant(), HoldAppointment::class, $s->customerId)],
    'mimo bránu' => [fn (Appointments $s) => $s->assistant()],
]);

it('Bára u zákazníka podrží s povolením oblasti bez srážky: termín je domluvený', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $hold = Appointments::ok($scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), Appointments::slot('2026-11-11 09:00')));

    expect($hold->data['state'])->toBe('agreed')
        ->and($scene->load(Appointments::id($hold))->state)->toBe(AppointmentState::Agreed)
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.agreed']);
});

it('Bára u zákazníka podrží s povolením oblasti čas jiného čekajícího termínu: čeká a srážka jde do myšlení, ne do otázky z kódu', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $b->customerId);
    $ofA = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));

    $hold = Appointments::ok($b->hold(GateCeiling::under($b->assistant(), HoldAppointment::class, $b->customerId), Appointments::slot('2026-11-11 09:00')));
    foreach (range(1, 3) as $run) {
        app(EventConsumers::class)->run();
    }

    expect([$hold->data['state'], $hold->data['collides_with_appointment_id']])->toBe(['awaiting_tradesman', $ofA])
        ->and($b->load(Appointments::id($hold))->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([])
        // Řešení srážky navrhne myšlení kartou `collision_resolution` (#352, část 4a).
        ->and($a->proposals('question'))->toBe([]);
});

it('Bára u zákazníka potvrdí bez povolení oblasti: odmítnutí pevnou hranicí se stopou v záznamu příkazů', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $confirm = $scene->confirm($scene->assistant(), $id);
    $logged = app(Actions::class)->outcomeOf($scene->assistant(), (string) $confirm->invocationId);

    expect($confirm->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and([$logged?->outcome, $logged?->reason])->toBe([Outcome::RejectedHardLimit, 'Termín potvrzuje řemeslník a zákazník, parťák jen s povolením oblasti.'])
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->events('appointment.agreed'))->toBe([]);
});

it('Bára u zákazníka termín čekající na řemeslníka nepotvrdí ani s povolením oblasti: potvrzení za něj je bez oblasti', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $confirm = $scene->confirm(GateCeiling::under($scene->assistant(), ConfirmAppointment::class, $scene->customerId), $id);

    expect([$confirm->outcome, $confirm->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('Bára za řemeslníka potvrdí bez ohledu na povolení oblasti: termín je domluvený', function (bool $granted) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $confirm = Appointments::ok($scene->confirm($scene->assistantFor(), $id));

    expect($confirm->data['state'])->toBe('agreed')
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('hypotetická další cesta do domluveného za cizí stranu skončí odmítnutím, ne domluveným termínem', function (Closure $actor) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = app(Actions::class)->run($actor($scene), new AgreeForTradesman($id));

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'transition_not_allowed'])
        ->and(app(Actions::class)->outcomeOf($actor($scene), (string) $result->invocationId)?->outcome)->toBe(Outcome::Rejected)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->events('appointment.agreed'))->toBe([]);
})->with([
    // Bára bez povolení oblasti za žádnou stranu nejedná.
    'Bára u zákazníka bez povolení oblasti' => [fn (Appointments $s) => $s->assistant()],
    // Aktér stranu má, ale jinou, než za kterou cesta domlouvá (review #1054, L1).
    'zákazník přes odkaz' => [fn (Appointments $s) => $s->customer()],
]);
