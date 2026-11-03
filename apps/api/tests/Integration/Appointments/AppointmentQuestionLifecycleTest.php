<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CistaDatabaze;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Otázky a připomínky k termínům z logu podle review PR #185: konzument nesmí na legitimní
 * změnu stavu selhat, otázky k termínu, který už nečeká, parťák stáhne, a připomínka zákazníkovi
 * se před napojením odchozích zpráv (#36) neztratí. Bez obalující transakce.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */
uses(CistaDatabaze::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    RecordingOutbound::reset();
});

/** Dvě podržení stejného času u Nováka a Dvořáka; vrátí scénu, první a druhé podržení. */
function appointmentCollision(): array
{
    $novak = Appointments::scene();
    $kept = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $later = $novak->otherCustomer()->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));

    return [$novak, $kept, $later];
}

it('pracovník, který přestal být aktivní, konzumenta nezasekne: otázka vznikne bez jiných časů', function () {
    [$scene, , $later] = appointmentCollision();
    DB::connection(Connections::OWNER)->update("update memberships set state = 'pending' where user_id = ?", [$scene->workerId]);

    app(EventConsumers::class)->run();
    $questions = $scene->proposals('question');

    expect($questions)->toHaveCount(1)
        ->and($questions[0]->subject_id)->toBe($later)
        ->and($questions[0]->payload['alternatives'])->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->count())->toBe(0);
});

it('jiné časy ve srážce začínají lhůtou podržení v době otázky, ne lhůtou prohraného podržení', function () {
    [$scene] = appointmentCollision();

    $this->travelTo(Appointments::at('2026-11-10 10:00'));
    app(EventConsumers::class)->run();

    expect($scene->proposals('question')[0]->payload['alternatives'][0]['starts_at'])->toBe(Appointments::at('2026-11-11 12:00')->utc()->toIso8601String());
});

it('otázku o srážce parťák stáhne, když obě podržení po lhůtě skončí', function () {
    [$scene] = appointmentCollision();
    app(EventConsumers::class)->run();

    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();

    expect(Proposals::load($scene->company, $scene->proposals('question')[0]->id)->status)->toBe(ProposalStatus::Withdrawn);
});

it('otázku „Uvolnit, nebo ještě počkat?“ parťák stáhne, když zákazník mezitím potvrdí', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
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

it('připomínka zákazníkovi počká na napojení odchozích zpráv a pak odejde jednou', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    app()->offsetUnset(OutboundMessages::class);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();

    $consumers = app(EventConsumers::class);
    $consumers->run();
    expect(RecordingOutbound::$sent)->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->pluck('consumer')->all())->toBe(['appointments.customer_reminders']);

    RecordingOutbound::reset();
    expect($consumers->retry('appointments.customer_reminders', $scene->company->id))->toBeTrue();
    $consumers->run();
    $consumers->run();

    expect(RecordingOutbound::$sent)->toHaveCount(1);
});

/** Nabídka na středu 9:00, otázka po lhůtě (úterý 12:00), pak zákazník čtvrtek 13:00 a řemeslník pátek 9:00. */
function appointmentRescheduledAfterQuestion(Appointments $scene): array
{
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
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
    $this->travelTo(Appointments::at('2026-11-11 10:00'));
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
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();
    $question = $scene->proposals('question')[0]->id;

    $this->travelTo(Appointments::at('2026-11-11 08:59'));
    Appointments::timers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    $this->travelTo(Appointments::at('2026-11-11 09:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    expect($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and(Proposals::load($scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(array_map(fn ($notice) => $notice->payload['text'], $scene->proposals('notice')))->toBe(['Zákazník termín nepotvrdil, uvolnil se.']);

    expect($scene->extend($scene->tradesman(), $id)->data['code'])->toBe('transition_not_allowed')
        ->and($scene->load($id)->hold_extended_at)->toBeNull();
});
