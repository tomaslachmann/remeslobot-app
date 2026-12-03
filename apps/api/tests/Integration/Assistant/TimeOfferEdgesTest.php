<?php

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TimeOfferFixtures;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Nabídnutý čas na hranách (#714): nový zákazník bez zakázky, zpráva v dalších stavech, opakovaná
 * nabídka, termín o více částech a začátek přesně teď. Nabídka je z pondělí 9. 11. 2026 10:00, běžná
 * lhůta z ní je úterý 10. 11. 12:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

it('nový zákazník bez zakázky: čas nabídnutý v pondělí jde v úterý podržet', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input($during, null, 'Zaměření koupelny'));

    expect($result->isError)->toBeFalse()
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1)
        ->and(HoldTurns::appointments($scene))->toHaveCount(1);
});

it('nový zákazník s povolenou oblastí: po 18:00 čas projde a je domluvený', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 19:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input($during, null, 'Zaměření koupelny'));

    expect($result->isError)->toBeFalse()
        ->and(HoldTurns::facts($result)['state'])->toBe('agreed')
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1);
});

it('nabídka platí i ve zprávě, která dorazila nebo ji zákazník přečetl', function (string $status) {
    $scene = Appointments::scene();
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during, $status);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect($scene->hold($scene->assistant(), $during)->ok())->toBeTrue();
})->with(['delivered', 'read']);

it('stejný čas nabídnutý znovu později drží lhůtu z první nabídky', function () {
    $scene = Appointments::scene();
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 13:00'));
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 14:00'));

    expect($scene->hold($scene->assistant(), $during)->ok())->toBeTrue();
});

it('u termínu o dvou částech rozhoduje pozdější lhůta z jejich nabídek', function () {
    $scene = Appointments::scene();
    $wednesday = Appointments::slot('2026-11-11 09:00', 120);
    $thursday = Appointments::slot('2026-11-12 09:00', 120);
    TimeOfferFixtures::offer($scene, $wednesday, kind: 'work');
    $this->travelTo(Appointments::at('2026-11-10 13:00'));
    TimeOfferFixtures::offer($scene, $thursday, kind: 'work');
    $this->travelTo(Appointments::at('2026-11-10 14:00'));

    expect($scene->hold($scene->assistant(), [$wednesday, $thursday], AppointmentKind::Work)->rejectionCode(''))->toBe('before_hold_deadline');
});

it('když je nabídnutá jen jedna část termínu, platí běžná lhůta', function () {
    $scene = Appointments::scene();
    $wednesday = Appointments::slot('2026-11-11 09:00', 120);
    TimeOfferFixtures::offer($scene, $wednesday, kind: 'work');
    $this->travelTo(Appointments::at('2026-11-10 09:00'));

    expect($scene->hold($scene->assistant(), [$wednesday, Appointments::slot('2026-11-12 09:00', 120)], AppointmentKind::Work)->rejectionCode(''))->toBe('before_hold_deadline');
});

it('části v různé dny: strop je večer před první z nich', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    $parts = [Appointments::slot('2026-11-11 09:00', 120), Appointments::slot('2026-11-12 09:00', 120)];
    foreach ($parts as $part) {
        TimeOfferFixtures::offer($scene, $part, kind: 'work');
    }
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold($scene->assistant(), $parts, AppointmentKind::Work);

    expect($hold->ok())->toBe($passes);
    if ($passes) {
        expect(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
    } else {
        expect($hold->reason)->toContain('nestihne ověřit');
    }
})->with(['před stropem' => ['2026-11-10 17:00', true], 'po stropu' => ['2026-11-10 19:00', false]]);

it('večer nabídnutý zítřejší odpolední čas jde podržet: běžná lhůta ho stihne i bez nabídky', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $during = Appointments::slot('2026-11-11 14:00');
    $this->travelTo(Appointments::at('2026-11-10 18:57'));
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 18:59'));

    $hold = $scene->hold($scene->assistant(), $during);

    expect($hold->ok())->toBeTrue()
        ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue();
});

it('večer nabídnutý zítřejší ranní čas podržet nejde: běžná lhůta ho nestihne', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-10 18:59'));

    $hold = $scene->hold($scene->assistant(), $during);

    expect($hold->ok())->toBeFalse()
        ->and($hold->reason)->toContain('nestihne ověřit');
});

it('čas, který začíná přesně teď, je pryč i s povolenou oblastí', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $during = Appointments::slot('2026-11-11 08:00');
    TimeOfferFixtures::offer($scene, $during);
    $this->travelTo(Appointments::at('2026-11-11 08:00'));

    $hold = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), $during);

    expect($hold->ok())->toBeFalse()
        ->and($hold->reason)->toContain('už je pryč');
});
