<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use Tests\Support\Appointments;
use Tests\Support\CistaDatabaze;
use Tests\Support\Proposals;

/*
 * Termíny, které systém uvolní po změně jiného termínu (zakladatel 3. 11. 2026, druhá část v #27):
 * přesun se zrušeným původním (bod 2) a podržení, které prohrálo srážku (bod 8). Z logu, proto
 * bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CistaDatabaze::class);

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
