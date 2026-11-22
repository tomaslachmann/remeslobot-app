<?php

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny, které systém uvolní po změně jiného termínu (zakladatel 3. 11. 2026, druhá část v #27):
 * přesun se zrušeným původním (bod 2) a podržení, které prohrálo srážku (bod 8). Srážku nese událost
 * `appointment.requested` a řešení navrhne myšlení (#352, část 4a); odpověď nad starou verzí termínu je
 * v `CollisionResolutionCardTest`. Z logu, proto bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

function runDependentReleases(): void
{
    foreach (range(1, 3) as $run) {
        app(EventConsumers::class)->run();
    }
}

it('zákazník zruší původní termín: čekající přesun se uvolní s ním a otázka k přesunu se stáhne', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-12 09:00'))));
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    runDependentReleases();
    $question = $scene->proposals('question')[0];
    expect($question->subject_id)->toBe($moved);

    Appointments::ok($scene->cancel($scene->customer(), $original));
    runDependentReleases();

    expect($scene->load($original)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($moved)->end_reason?->value)->toBe('original_cancelled')
        ->and(Proposals::load($scene->company, $question->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(array_column(array_map(fn ($notice) => $notice->payload, $scene->proposals('notice')), 'text'))
        ->not->toContain('Zákazník nabídnutý termín odmítl.');
});

it('přesun, který překrývá svůj původní termín, srážku neprohraje', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $original, Appointments::slot('2026-11-11 09:30'))));

    runDependentReleases();

    expect($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('řemeslník potvrdí jedno ze dvou podržení přímo, bez otázky: druhé se uvolní, nabídka čekající na zákazníka zůstane', function () {
    $novak = Appointments::scene();
    $kept = $novak->held($novak->customer(), Appointments::slot('2026-11-11 09:00'));
    $later = $novak->otherCustomer()->held($novak->assistant(), Appointments::slot('2026-11-11 09:30'));
    $offer = $novak->otherCustomer('603333444')->held($novak->tradesman(), Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($novak->confirm($novak->tradesman(), $kept));
    runDependentReleases();

    expect($novak->load($later)->end_reason?->value)->toBe('lost_collision')
        ->and($novak->load($offer)->state)->toBe(AppointmentState::AwaitingCustomer);
});

/** ID termínů, které jmenují události `appointment.requested` termínu `$id` jako srážku. */
function dependentCollidesWith(Appointments $scene, string $id): array
{
    return array_values(array_filter(array_map(
        fn (array $event) => $event['payload']['collides_with_appointment_id'] ?? null,
        array_filter($scene->events('appointment.requested'), fn (array $event) => $event['aggregate_id'] === $id),
    )));
}

it('parťák s povolením zákazníka B podrží čas čekajícího podržení zákazníka A: B čeká, A zůstane, srážka je v události a otázku kód nezaloží', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $b->customerId);
    $ofA = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));

    // Manažer k review #348, kolo 2, B2: rovnou domluvené jen bez srážky, jinak rozhodne řemeslník.
    $ofB = $b->held(GateCeiling::under($b->assistant(), HoldAppointment::class, $b->customerId), Appointments::slot('2026-11-11 09:00'));
    runDependentReleases();

    // Řešení srážky navrhne myšlení (#352, část 4a); konzument logu otázku srážky nezakládá.
    expect($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($b->load($ofB)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([])
        ->and(dependentCollidesWith($b, $ofB))->toBe([$ofA])
        ->and($a->proposals('question'))->toBe([]);
});

it('parťák s povolením zákazníka A podrží čas, který řemeslník nabídl zákazníkovi B: A čeká, srážka je v události a nabídka B platí', function (Closure $offer) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $offerOfB = $offer($b);
    $before = [$b->load($offerOfB)->state, $b->load($offerOfB)->version];

    // Review #348, kolo 4, S1: srážku rozhodne řemeslník, ne lhůta podržení (zakladatel 3. 11. 2026, #352).
    $ofA = $a->held(GateCeiling::under($a->assistant(), HoldAppointment::class, $a->customerId), Appointments::slot('2026-11-11 09:00'));
    runDependentReleases();

    // Kartu řešení (nabídka čas drží, podržení prohraje) navrhne myšlení; kroky a accept jsou v `CollisionResolutionToolTest`.
    expect($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(dependentCollidesWith($a, $ofA))->toBe([$offerOfB])
        ->and($a->proposals('question'))->toBe([])
        ->and([$b->load($offerOfB)->state, $b->load($offerOfB)->version])->toBe($before)
        ->and($before[0])->toBe(AppointmentState::AwaitingCustomer);
})->with([
    'nabídka nového termínu' => [fn (Appointments $b) => $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'))],
    'přesun domluveného termínu' => [fn (Appointments $b) => Appointments::id(Appointments::ok(
        $b->propose($b->tradesman(), $b->agreed(Appointments::slot('2026-11-12 09:00')), Appointments::slot('2026-11-11 09:00')),
    ))],
]);
