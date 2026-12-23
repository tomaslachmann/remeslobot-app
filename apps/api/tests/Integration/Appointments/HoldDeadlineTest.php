<?php

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Lhůta na potvrzení jako jedna definice (`HoldDeadline`, zakladatel 3. 12. 2026: „nadefinovat spravne jednou misto
 * lepit vyjimky“; 3. 12. 2026 výběrem „Večer před termínem (Doporučeno)“ a „Rezerva 2 hodiny (Doporučeno)“): čas
 * čekající na potvrzení má lhůtu min(12:00 dalšího pracovního dne, 18:00 den před termínem) a jde podržet, jen když
 * do 18:00 den před ním zbývají víc než dvě hodiny. Stejnou mez má i rovnou domluvený čas (povolená oblast; rozhodl
 * orchestrátor 5. 12. 2026, #1793: zítřek jen do 16:00).
 * Na tom, jestli Bára čas dřív nabídla, nezáleží. Pásmo Praha, pracovní doba Po–Pá 8–16, týden od pondělí 9. 11. 2026.
 *
 * | teď | čas | čeká na potvrzení | výsledek |
 * |---|---|---|---|
 * | čt 18:57 | pá 14:00 | ano | nejde, „nestihne ověřit“; Bára dostane jiné časy od pondělí (út 17. 11. je svátek) |
 * | út 9:00 | st 8:00 | ano | jde, lhůta út 18:00 |
 * | út 15:59 | st 8:00 | ano | jde, lhůta út 18:00 |
 * | út 16:00, 17:59, 18:00 | st 8:00 | ano | nejde (rezerva) |
 * | út 9:00 | čt 14:00 | ano | jde, lhůta st 12:00 |
 * | út 19:00 | st 8:00 i 14:00 | ano | nejde |
 * | út 15:00 | st 8:00 | ne | jde, domluvený, lhůta út 18:00 |
 * | út 16:00, 19:00 | st 8:00 / 14:00 | ne | nejde, „nestihne ověřit“ (stejná mez jako u čekajícího) |
 * | út 9:00 | út 15:00 | ano i ne | nejde |
 * | pá 15:00 | po 14:00 | ano | jde, lhůta ne 18:00 |
 * | pá 19:00 | po 8:00 | ano | jde, lhůta ne 18:00 |
 * | ne 15:59 | po 8:00 | ano | jde, lhůta ne 18:00 |
 * | ne 16:00 | po 8:00 | ano | nejde |
 * | Tokio po 15:59 / 16:00 | út 8:00 | ano | jde s lhůtou po 18:00 tokijského času / nejde |
 * | út 16:00 | st 9:00, přesun čekající na zákazníka | ano | nejde; v 15:00 jde |
 * | út 9:00, 15:59 | st 8:00, nabídl řemeslník | ano | jde, lhůta út 18:00 jako z kalendáře (zakladatel 23. 12. 2026) |
 * | út 16:00, 19:00 | st 8:00, nabídl řemeslník | ano | jde, lhůta je začátek termínu |
 * | út 19:00 | st 8:00, nový zákazník | ne | nejde, Bára dostane volné časy, poptávka nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

it('čas čekající na řemeslníka jde podržet, jen když lhůta na potvrzení je v budoucnu', function (string $now, string $start, ?string $deadline) {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold($scene->assistant(), Appointments::slot($start));

    expect($hold->ok())->toBe($deadline !== null);
    if ($deadline !== null) {
        expect($hold->data['state'])->toBe(AppointmentState::AwaitingTradesman->value)
            ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at($deadline)))->toBeTrue();
    } else {
        expect($hold->data['code'])->toBe('before_hold_deadline');
    }
})->with([
    'čt 18:57, pá 14:00' => ['2026-11-12 18:57', '2026-11-13 14:00', null],
    'út 9:00, st 8:00' => ['2026-11-10 09:00', '2026-11-11 08:00', '2026-11-10 18:00'],
    'út 15:59, st 8:00' => ['2026-11-10 15:59', '2026-11-11 08:00', '2026-11-10 18:00'],
    'út přesně 16:00, st 8:00' => ['2026-11-10 16:00', '2026-11-11 08:00', null],
    'út 17:59, st 8:00' => ['2026-11-10 17:59', '2026-11-11 08:00', null],
    'út přesně 18:00, st 8:00' => ['2026-11-10 18:00', '2026-11-11 08:00', null],
    'út 9:00, čt 14:00' => ['2026-11-10 09:00', '2026-11-12 14:00', '2026-11-11 12:00'],
    'út 19:00, st 8:00' => ['2026-11-10 19:00', '2026-11-11 08:00', null],
    'út 19:00, st 14:00' => ['2026-11-10 19:00', '2026-11-11 14:00', null],
    'út 9:00, út 15:00' => ['2026-11-10 09:00', '2026-11-10 15:00', null],
    'pá 15:00, po 14:00' => ['2026-11-13 15:00', '2026-11-16 14:00', '2026-11-15 18:00'],
    'pá 19:00, po 8:00' => ['2026-11-13 19:00', '2026-11-16 08:00', '2026-11-15 18:00'],
    'ne 15:59, po 8:00' => ['2026-11-15 15:59', '2026-11-16 08:00', '2026-11-15 18:00'],
    'ne přesně 16:00, po 8:00' => ['2026-11-15 16:00', '2026-11-16 08:00', null],
    'ne přesně 18:00, po 8:00' => ['2026-11-15 18:00', '2026-11-16 08:00', null],
]);

it('čas nabídnutý řemeslníkem má stejnou lhůtu jako čas z kalendáře; když do večera před termínem rezerva nezbývá, platí do začátku termínu', function (string $now, string $start, string $deadline) {
    $scene = Appointments::scene();
    $this->travelTo(Appointments::at($now));
    $offered = $scene->held($scene->tradesman(), Appointments::slot($start));
    $moving = $scene->held($scene->tradesman(), Appointments::slot('2026-11-26 09:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $moving, Appointments::slot($start)));

    foreach ([$offered, $moving] as $id) {
        expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
            ->and($scene->load($id)->hold_expires_at?->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->toBe($deadline);
    }
})->with([
    'út 9:00, st 8:00' => ['2026-11-10 09:00', '2026-11-11 08:00', '2026-11-10 18:00'],
    'út 15:59, st 8:00' => ['2026-11-10 15:59', '2026-11-11 08:00', '2026-11-10 18:00'],
    'út 9:00, čt 14:00' => ['2026-11-10 09:00', '2026-11-12 14:00', '2026-11-11 12:00'],
    'pá 15:00, po 14:00' => ['2026-11-13 15:00', '2026-11-16 14:00', '2026-11-15 18:00'],
    'út přesně 16:00, st 8:00' => ['2026-11-10 16:00', '2026-11-11 08:00', '2026-11-11 08:00'],
    'út 19:00, st 8:00' => ['2026-11-10 19:00', '2026-11-11 08:00', '2026-11-11 08:00'],
    'út 19:00, st 14:00: běžná lhůta je dřív než začátek' => ['2026-11-10 19:00', '2026-11-11 14:00', '2026-11-11 12:00'],
    'út 9:00, út 15:00' => ['2026-11-10 09:00', '2026-11-10 15:00', '2026-11-10 15:00'],
]);

it('po večeru před termínem Bára dostane, že se čas nestihne ověřit, a jiné časy, které podržet jde', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $this->travelTo(Appointments::at('2026-11-12 18:57'));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-13 14:00'), $scene->jobId));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Ten čas se už do večera před termínem nestihne ověřit.')
        // Úterý 17. 11. je svátek.
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-16 08:00', '2026-11-18 08:00'])
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

it('s povolenou oblastí platí stejná mez: do 16:00 je zítřejší čas rovnou domluvený, potom ne', function (string $now, string $start, ?string $expires) {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), Appointments::slot($start));

    expect($hold->ok())->toBe($expires !== null);
    if ($expires !== null) {
        expect($hold->data['state'])->toBe(AppointmentState::Agreed->value)
            ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at($expires)))->toBeTrue();
    } else {
        expect($hold->data['code'])->toBe('before_hold_deadline')
            ->and($hold->reason)->toContain('nestihne ověřit');
    }
})->with([
    'út 15:00, st 8:00' => ['2026-11-10 15:00', '2026-11-11 08:00', '2026-11-10 18:00'],
    'út přesně 16:00, st 8:00' => ['2026-11-10 16:00', '2026-11-11 08:00', null],
    'út 19:00, st 8:00' => ['2026-11-10 19:00', '2026-11-11 08:00', null],
    'út 19:00, st 14:00' => ['2026-11-10 19:00', '2026-11-11 14:00', null],
]);

it('dnešní čas ani čas, který začíná teď, nejde podržet ani s povolenou oblastí', function (bool $granted, string $now, string $start) {
    $scene = Appointments::scene();
    GrantedAreas::install($granted, onlyFor: $scene->customerId);
    $this->travelTo(Appointments::at($now));
    $actor = $granted ? GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId) : $scene->assistant();

    $hold = $scene->hold($actor, Appointments::slot($start));

    expect($hold->ok())->toBeFalse()
        ->and($hold->data['code'])->toBe('before_hold_deadline')
        ->and($hold->reason)->toContain('nedomlouvá dnešek');
})->with([
    'čeká, út 15:00' => [false, '2026-11-10 09:00', '2026-11-10 15:00'],
    'domluvený, út 15:00' => [true, '2026-11-10 09:00', '2026-11-10 15:00'],
    'domluvený, začíná teď' => [true, '2026-11-11 08:00', '2026-11-11 08:00'],
]);

it('nový zákazník s povolenou oblastí: po mezi zítřejší čas neprojde, Bára dostane volné časy a poptávka nevznikne', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $this->travelTo(Appointments::at('2026-11-10 19:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 08:00'), null, 'Zaměření koupelny'));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Ten čas se už do večera před termínem nestihne ověřit.')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-12 08:00', '2026-11-13 08:00'])
        ->and(HoldTurns::enquiries($scene))->toBe([])
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

it('nový zákazník s povolenou oblastí: do meze je zítřejší čas rovnou domluvený', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $this->travelTo(Appointments::at('2026-11-10 15:00'));

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 08:00'), null, 'Zaměření koupelny'));

    expect($result->isError)->toBeFalse()
        ->and(HoldTurns::facts($result)['state'])->toBe('agreed')
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1);
});

it('když srážka vrátí podržení s povolenou oblastí do čekání, strop platí', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $during = Appointments::slot('2026-11-11 08:00');
    $other = $scene->otherCustomer();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $other->held($other->tradesman(), $during);
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold(GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId), $during);

    expect($hold->ok())->toBe($passes);
    if ($passes) {
        expect($hold->data['state'])->toBe(AppointmentState::AwaitingTradesman->value)
            ->and(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
    } else {
        expect($hold->reason)->toContain('nestihne ověřit');
    }
})->with(['před rezervou' => ['2026-11-10 15:00', true], 'v rezervě' => ['2026-11-10 17:00', false], 'po stropu' => ['2026-11-10 18:30', false]]);

it('části v různé dny: strop je večer před první z nich', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    $parts = [Appointments::slot('2026-11-11 09:00', 120), Appointments::slot('2026-11-12 09:00', 120)];
    $this->travelTo(Appointments::at($now));

    $hold = $scene->hold($scene->assistant(), $parts, AppointmentKind::Work);

    expect($hold->ok())->toBe($passes);
    if ($passes) {
        expect(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
    } else {
        expect($hold->reason)->toContain('nestihne ověřit');
    }
})->with(['před rezervou' => ['2026-11-10 15:00', true], 'v rezervě' => ['2026-11-10 17:00', false], 'po stropu' => ['2026-11-10 19:00', false]]);

it('firma v jiném pásmu: večer před termínem i lhůta jsou v jejím čase', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetRawTimezone('Asia/Tokyo'));
    // Pražské 7:59 je v Tokiu 15:59, pražských 8:00 tokijských 16:00.
    $this->travelTo(Appointments::at($now));
    $start = CarbonImmutable::parse('2026-11-10 08:00', 'Asia/Tokyo');

    $hold = $scene->hold($scene->assistant(), new TimeRange($start, $start->addHour()));

    expect($hold->ok())->toBe($passes);
    if ($passes) {
        expect(CarbonImmutable::parse($hold->data['hold_expires_at'])->equalTo(CarbonImmutable::parse('2026-11-09 18:00', 'Asia/Tokyo')))->toBeTrue();
    }
})->with(['Tokio 15:59' => ['2026-11-09 07:59', true], 'Tokio přesně 16:00' => ['2026-11-09 08:00', false]]);

it('přesun, který čeká na zákazníka (parťák s povolenou oblastí za řemeslníka), má stejnou mez i strop', function (string $now, bool $passes) {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $id = $scene->agreed(Appointments::slot('2026-11-12 09:00'));
    $this->travelTo(Appointments::at($now));

    $moved = $scene->propose(GateCeiling::under($scene->assistant(), ProposeAppointmentTime::class, $scene->customerId), $id, Appointments::slot('2026-11-11 09:00'));

    expect($moved->ok())->toBe($passes);
    if ($passes) {
        expect($moved->data['state'])->toBe(AppointmentState::AwaitingCustomer->value)
            ->and($scene->load($moved->data['appointment_id'])->hold_expires_at?->equalTo(Appointments::at('2026-11-10 18:00')))->toBeTrue();
    } else {
        expect($moved->data['code'])->toBe('before_hold_deadline');
    }
})->with(['út 15:00' => ['2026-11-10 15:00', true], 'út 16:00' => ['2026-11-10 16:00', false]]);
