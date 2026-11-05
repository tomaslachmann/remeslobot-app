<?php

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;

/*
 * Termíny, které systém uvolní po změně jiného termínu (zakladatel 3. 11. 2026, druhá část v #27):
 * přesun se zrušeným původním (bod 2) a podržení, které prohrálo srážku (bod 8), i otázky srážky,
 * které tomu předchází. Z logu, proto bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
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

it('parťák s povolením zákazníka B podrží čas čekajícího podržení zákazníka A: B čeká, A zůstane a řemeslník dostane otázku srážky', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $b->customerId);
    $ofA = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));

    // Manažer k review #348, kolo 2, B2: rovnou domluvené jen bez srážky, jinak rozhodne řemeslník.
    $ofB = $b->held(GateCeiling::under($b->assistant(), HoldAppointment::class, $b->customerId), Appointments::slot('2026-11-11 09:00'));
    runDependentReleases();

    expect($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($b->load($ofB)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($a->events('appointment.agreed'))->toBe([])
        ->and(array_map(fn ($question) => [$question->subject_id, $question->payload['kept_appointment_id']], $a->proposals('question')))->toBe([[$ofB, $ofA]]);
});

it('parťák s povolením zákazníka A podrží čas, který řemeslník nabídl zákazníkovi B: A čeká, řemeslník dostane otázku srážky a nabídka B platí', function (Closure $offer) {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $offerOfB = $offer($b);
    $before = [$b->load($offerOfB)->state, $b->load($offerOfB)->version];

    // Review #348, kolo 4, S1: srážku rozhodne řemeslník, ne lhůta podržení (zakladatel 3. 11. 2026, #352).
    $ofA = $a->held(GateCeiling::under($a->assistant(), HoldAppointment::class, $a->customerId), Appointments::slot('2026-11-11 09:00'));
    runDependentReleases();
    $questions = $a->proposals('question');

    expect($a->load($ofA)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(array_map(fn ($question) => [$question->subject_id, $question->payload['kind'], $question->payload['kept_appointment_id']], $questions))
        ->toBe([[$ofA, 'appointment_offer_collision', $offerOfB]])
        ->and([$b->load($offerOfB)->state, $b->load($offerOfB)->version])->toBe($before)
        ->and($before[0])->toBe(AppointmentState::AwaitingCustomer);

    // Návrh řešení: nabídka B čas drží, podržení A srážku prohraje (rozhodnutí manažera z „proste
    // idealni asistent“): `lost_collision` je signál, aby Hlídač zákazníkovi A nabídl jiné časy.
    Proposals::answer($a->company, $a->workerId, $questions[0]->id, ['option' => 'accept']);
    runDependentReleases();

    expect([$a->load($ofA)->state, $a->load($ofA)->end_reason?->value])->toBe([AppointmentState::Released, 'lost_collision'])
        ->and(array_column(array_values(array_filter($a->events('appointment.released'), fn (array $event) => $event['aggregate_id'] === $ofA)), 'payload'))
        ->toBe([['job_id' => $a->jobId, 'reason' => 'lost_collision']])
        ->and([$b->load($offerOfB)->state, $b->load($offerOfB)->version])->toBe($before)
        ->and(Appointments::ok($b->confirm($b->customer(), $offerOfB))->data['state'])->toBe('agreed');
})->with([
    'nabídka nového termínu' => [fn (Appointments $b) => $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'))],
    'přesun domluveného termínu' => [fn (Appointments $b) => Appointments::id(Appointments::ok(
        $b->propose($b->tradesman(), $b->agreed(Appointments::slot('2026-11-12 09:00')), Appointments::slot('2026-11-11 09:00')),
    ))],
]);

it('stará odpověď na otázku srážky s nabídkou podržení neuvolní: zákazník A ho mezitím posunul a odpověď skončí konfliktem verze', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    GrantedAreas::install(true, onlyFor: $a->customerId);
    $offerOfB = $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $ofA = $a->held(GateCeiling::under($a->assistant(), HoldAppointment::class, $a->customerId), Appointments::slot('2026-11-11 09:00'));
    runDependentReleases();
    $question = $a->proposals('question')[0];

    // Review #348, kolo 5, S1: posunuté podržení dál čeká na řemeslníka a s nabídkou B se pořád kryje,
    // takže překryv ve `lostTo` sám nestačí; čas 9:30 řemeslník neviděl, chrání ho jen verze z otázky.
    Appointments::ok($a->propose($a->customer(), $ofA, Appointments::slot('2026-11-11 09:30')));
    $moved = [$a->load($ofA)->state, $a->load($ofA)->version];
    Proposals::answer($a->company, $a->workerId, $question->id, ['option' => 'accept']);
    runDependentReleases();

    expect($question->payload['kind'])->toBe('appointment_offer_collision')
        ->and($moved[0])->toBe(AppointmentState::AwaitingTradesman)
        ->and([$a->load($ofA)->state, $a->load($ofA)->version])->toBe($moved)
        ->and(array_filter($a->events('appointment.released'), fn (array $event) => $event['aggregate_id'] === $ofA))->toBe([])
        ->and(Proposals::load($a->company, $question->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(CompanyContext::run($a->company->id, fn () => AssistantStep::query()->where('proposal_id', $question->id)->whereNotNull('deferred_command')->sole()->result['outcome'] ?? null))
        ->toBe('conflict')
        ->and($b->load($offerOfB)->state)->toBe(AppointmentState::AwaitingCustomer);
});
