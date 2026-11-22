<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Otázky k termínům z logu podle review PR #185: konzument nesmí na legitimní změnu stavu selhat (ani u srážky,
 * jejíž otázku od #352 části 4a kód nezakládá) a otázky k termínu, který už nečeká, parťák stáhne. Připomínku
 * zákazníkovi posílá myšlení (#231, `WatcherConfirmReminderTest`). Bez obalující transakce.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::at('2026-11-09 10:00');
    RecordingOutbound::reset();
});

it('pracovník, který přestal být aktivní, konzumenta nezasekne ani u srážky dvou podržení', function () {
    $scene = Appointments::scene();
    $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $scene->otherCustomer()->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    DB::connection(Connections::OWNER)->update("update memberships set state = 'pending' where user_id = ?", [$scene->workerId]);

    app(EventConsumers::class)->run();

    // Otázku srážky kód nezakládá, řešení navrhne myšlení (#352, část 4a); stažení karty je v `CollisionResolutionCardTest`.
    expect($scene->proposals('question'))->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->count())->toBe(0);
});

it('otázku „Uvolnit, nebo ještě počkat?“ parťák stáhne, když zákazník mezitím potvrdí', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 09:00');
    Appointments::timers();
    Outbound::at('2026-11-10 12:00');
    Appointments::timers();
    app(EventConsumers::class)->run();

    Appointments::ok($scene->confirm($scene->customer(), $id));
    app(EventConsumers::class)->run();

    expect(Proposals::load($scene->company, $scene->proposals('question')[0]->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('první podržení zákazníkem má oznámení o novém termínu, ne o jiném čase', function () {
    $scene = Appointments::scene();
    $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    app(EventConsumers::class)->run();

    expect(array_map(fn ($notice) => $notice->payload['text'], $scene->proposals('notice')))->toBe(['Zákazník si vybral termín, čeká na tvoje potvrzení.']);
});

/** Nabídka na středu 9:00, otázka po lhůtě (úterý 12:00), pak zákazník čtvrtek 13:00 a řemeslník pátek 9:00. */
function appointmentRescheduledAfterQuestion(Appointments $scene): array
{
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 12:00');
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();
    $question = $scene->proposals('question')[0]->id;

    Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 13:00')));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-13 09:00')));

    return [$id, $question];
}

it('otázku ke staršímu času parťák stáhne, když termín dostane nový čas', function () {
    $scene = Appointments::scene();
    [$id, $question] = appointmentRescheduledAfterQuestion($scene);

    app(EventConsumers::class)->run();

    expect(Proposals::load($scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('stará odpověď „Uvolnit“ neuvolní novější nabídku: příkaz nese verzi termínu z otázky', function () {
    $scene = Appointments::scene();
    [$id, $question] = appointmentRescheduledAfterQuestion($scene);

    Proposals::answer($scene->company, $scene->workerId, $question, ['option' => 'release']);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($scene->load($id)->end_reason)->toBeNull();
});

it('termín čekající na zákazníka, kterému po výpadku uběhl začátek, se uvolní a řemeslník dostane oznámení', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-11 10:00');
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();

    expect($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->proposals('question'))->toBe([])
        ->and(array_map(fn ($notice) => $notice->payload['text'], $scene->proposals('notice')))->toBe(['Zákazník termín nepotvrdil, uvolnil se.']);
});

it('otázka před začátkem bez odpovědi: termín se začátkem uvolní s oznámením, pozdní „počkat“ ho neprodlouží', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Outbound::at('2026-11-10 12:00');
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();
    $question = $scene->proposals('question')[0]->id;

    Outbound::at('2026-11-11 08:59');
    Appointments::timers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    Outbound::at('2026-11-11 09:00');
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    expect($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and(Proposals::load($scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(array_map(fn ($notice) => $notice->payload['text'], $scene->proposals('notice')))->toBe(['Zákazník termín nepotvrdil, uvolnil se.']);

    expect($scene->extend($scene->tradesman(), $id)->data['code'])->toBe('transition_not_allowed')
        ->and($scene->load($id)->hold_extended_at)->toBeNull();
});
