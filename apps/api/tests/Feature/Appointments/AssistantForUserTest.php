<?php

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use Tests\Support\Appointments;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny a parťák za uživatele (#212): pevné hranice parťáka platí jen pro parťáka, který za
 * uživatele nejedná. Parťák v rozhovoru s řemeslníkem termín potvrdí a podrží i práci; jestli
 * se nejdřív zeptá, rozhoduje třída rizika podle povolení oblasti (brána), ne `Actions::run`.
 * Parťák v rozhovoru se zákazníkem smí totéž jen pod stropem brány s povolenou oblastí v rozsahu
 * zákazníka (#344, zakladatel 3. 11. 2026: „Potvrdit i držet čas na práci“).
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('parťák za uživatele potvrdí termín i podrží práci; bez povolení brána navrhne, s povolením provede a oznámí', function (bool $granted, Verdict $verdict) {
    GrantedAreas::install($granted);
    $scene = Appointments::scene();
    $policy = app(RiskPolicy::class);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $work = $scene->hold($scene->assistantFor(), Appointments::slot('2026-11-12 09:00', 120), AppointmentKind::Work);
    $confirm = $scene->confirm($scene->assistantFor(), $id);

    expect($policy->decide($scene->assistantFor(), ConfirmAppointment::class)->verdict)->toBe($verdict)
        ->and($policy->decide($scene->assistantFor(), HoldAppointment::class)->verdict)->toBe($verdict)
        ->and($work->outcome)->toBe(Outcome::Ok)
        ->and($confirm->outcome)->toBe(Outcome::Ok)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->load(Appointments::id($work))->state)->toBe(AppointmentState::AwaitingCustomer);
})->with([
    'bez povolení oblasti' => [false, Verdict::Propose],
    's povolením oblasti' => [true, Verdict::ExecuteAndNotify],
]);

it('parťák v rozhovoru se zákazníkem mimo bránu (bez stropu) termín nepotvrdí ani nepodrží práci: pevná hranice', function (bool $granted) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect($scene->hold($scene->assistant(), Appointments::slot('2026-11-12 09:00', 120), AppointmentKind::Work)->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($scene->confirm($scene->assistant(), $id)->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('parťák v rozhovoru se zákazníkem s povolením oblasti v jeho rozsahu termín potvrdí za řemeslníka i podrží práci (rovnou domluvenou); bez povolení ne', function (bool $granted, Outcome $outcome, ?string $code, AppointmentState $state, Outcome $workOutcome) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted, onlyFor: $scene->customerId);
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $work = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), Appointments::slot('2026-11-12 09:00', 120), AppointmentKind::Work);
    $confirm = $scene->confirm(GateCeiling::under($scene->assistant(), ConfirmAppointment::class, $scene->customerId), $id);

    expect($work->outcome)->toBe($workOutcome)
        ->and([$confirm->outcome, $confirm->data['code'] ?? null])->toBe([$outcome, $code])
        ->and($scene->load($id)->state)->toBe($state)
        // S povolením je podržená práce rovnou domluvená (zakladatel k PR #348: „Rovnou domluvený“).
        ->and($scene->events('appointment.'))->toHaveCount($granted ? 4 : 1);
    if ($granted) {
        expect($scene->load(Appointments::id($work))->state)->toBe(AppointmentState::Agreed);
    }
})->with([
    // Potvrzení by brána navrhla: strop pustí jen volné akce, termín dál čeká na řemeslníka. Podržení
    // brána bez povolení pustí (G1 k #345), práci ale bez povolení odmítne pevná hranice.
    'bez povolení oblasti' => [false, Outcome::Rejected, VerdictCeiling::ABOVE_CEILING, AppointmentState::AwaitingTradesman, Outcome::RejectedHardLimit],
    's povolením oblasti' => [true, Outcome::Ok, null, AppointmentState::Agreed, Outcome::Ok],
]);
