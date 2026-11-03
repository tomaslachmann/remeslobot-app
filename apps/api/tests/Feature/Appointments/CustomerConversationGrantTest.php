<?php

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Calendar\AppointmentState;
use Tests\Support\Appointments;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny v rozhovoru se zákazníkem s povolením oblasti (#344) na úrovni akce: brána nastaví
 * strop verdiktu s rozsahem zákazníka tahu a `Actions::run` ho vynutí. Nástroj `hold_survey`
 * zapojí #345; tady strop staví {@see GateCeiling} stejně jako brána.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('podržení zaměření ve volném čase: bez povolení oblasti čeká na řemeslníka, s povolením ho parťák drží a řemeslník dostane zprávu', function (bool $granted, Verdict $verdict, Outcome $outcome) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted, onlyFor: $scene->customerId);

    $hold = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), Appointments::slot('2026-11-11 09:00'));

    // Proveď a oznam = provede se a řemeslník dostane zprávu; navrhni = návrh čeká na řemeslníka.
    expect(app(RiskPolicy::class)->decide($scene->assistant(), HoldAppointment::class, $scene->customerId)->verdict)->toBe($verdict)
        ->and($hold->outcome)->toBe($outcome)
        ->and($scene->events('appointment.requested'))->toHaveCount($granted ? 1 : 0);
    if ($granted) {
        expect($scene->load(Appointments::id($hold))->state)->toBe(AppointmentState::AwaitingTradesman);
    }
})->with([
    'bez povolení oblasti' => [false, Verdict::Propose, Outcome::Rejected],
    's povolením oblasti' => [true, Verdict::ExecuteAndNotify, Outcome::Ok],
]);

it('povolení v rozsahu zákazníka A: parťák potvrdí termín zákazníka A, u zákazníka B ne', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $ofA = $a->held($a->assistant(), Appointments::slot('2026-11-11 09:00'));
    $ofB = $b->held($b->assistant(), Appointments::slot('2026-11-11 13:00'));

    $forB = $b->confirm(GateCeiling::under($b->assistant(), ConfirmAppointment::class, $b->customerId), $ofB);
    $forA = $a->confirm(GateCeiling::under($a->assistant(), ConfirmAppointment::class, $a->customerId), $ofA);

    expect([$forB->outcome, $forB->data['code'] ?? null])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and($forA->outcome)->toBe(Outcome::Ok)
        ->and($b->load($ofB)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->load($ofA)->state)->toBe(AppointmentState::Agreed);
});

it('zákazník B, který tvrdí, že jde o zákazníka A, povolení zákazníka A nedostane: akce jiného zákazníka, než rozsahu stropu, se neprovede', function (?string $onlyFor) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $onlyFor === 'A' ? $a->customerId : null);
    $ofA = $a->held($a->assistant(), Appointments::slot('2026-11-11 09:00'));

    // Rozsah je zákazník tahu (B), termín z argumentu modelu patří zákazníkovi A.
    $result = $b->confirm(GateCeiling::under($b->assistant(), ConfirmAppointment::class, $b->customerId), $ofA);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([]);
})->with([
    'povolení jen pro zákazníka A' => ['A'],
    'povolení pro všechny zákazníky' => [null],
]);

it('parťák s povolením za řemeslníka potvrzuje, ale jiný čas za něj nenavrhne', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = $scene->propose(GateCeiling::under($scene->assistant(), ProposeAppointmentTime::class, $scene->customerId), $id, Appointments::slot('2026-11-11 13:00'));

    expect([$result->outcome, $result->data['code'] ?? null])->toBe([Outcome::Rejected, 'not_a_party'])
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});
