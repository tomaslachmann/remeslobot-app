<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use Tests\Support\Appointments;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny a parťák za uživatele (#212): pevné hranice parťáka platí jen pro parťáka, který za
 * uživatele nejedná. Parťák v rozhovoru s řemeslníkem termín potvrdí a podrží i práci; jestli
 * se nejdřív zeptá, rozhoduje třída rizika podle povolení oblasti (brána), ne `Actions::run`.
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

it('parťák bez uživatele (rozhovor se zákazníkem) termín nepotvrdí ani nepodrží práci: pevná hranice', function (bool $granted) {
    GrantedAreas::install($granted);
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    // TODO(#213): s povolenou oblastí termínů smí i tady („Potvrdit i držet čas na práci“).
    expect($scene->hold($scene->assistant(), Appointments::slot('2026-11-12 09:00', 120), AppointmentKind::Work)->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($scene->confirm($scene->assistant(), $id)->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);
