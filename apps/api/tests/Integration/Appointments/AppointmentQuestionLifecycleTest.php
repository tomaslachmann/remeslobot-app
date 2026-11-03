<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Otázky a připomínky k termínům z logu podle review PR #185: konzument nesmí na legitimní
 * změnu stavu selhat, otázky k termínu, který už nečeká, parťák stáhne, a připomínka zákazníkovi
 * jde trvale zapojeným portem odchozích zpráv (#36); odmítnutí firmu neodloží. Bez obalující
 * transakce.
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

it('připomínka jde trvale zapojeným portem jako zahajovaná zpráva: odejde jednou SMS s oznámením AI', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();

    $consumers = app(EventConsumers::class);
    $consumers->run();
    $consumers->run();
    Outbound::dispatch('2026-11-10 09:30');
    $roomId = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $sent = Outbound::outgoing($scene->company, $roomId);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Assistant)
        ->and($sent[0]->channel)->toBe('sms')
        ->and($sent[0]->status)->toBe(OutboundStatus::Sent)
        ->and($sent[0]->ai_disclosure)->toBeTrue()
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->count())->toBe(0);
});

it('firma pracuje v sobotu: připomínka k sobotní lhůtě odejde v sobotu v 10:00, ne až v pondělí po lhůtě', function () {
    $scene = Appointments::scene();
    $hours = [['08:00', '16:00']];
    CompanyActions::run($scene->company, new SetCalendarSettings(array_fill(1, 6, $hours), Appointments::SURVEY_MINUTES, 1));
    $this->travelTo(Appointments::at('2026-11-13 10:00'));
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-16 09:00'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-14 10:00'));
    Appointments::timers();

    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-14 10:01');
    $roomId = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $sent = Outbound::outgoing($scene->company, $roomId);

    expect(Outbound::zulu($scene->load($id)->hold_expires_at))->toBe('2026-11-14 11:00')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->status)->toBe(OutboundStatus::Sent)
        ->and($sent[0]->send_window)->toBe('weekends')
        ->and(Outbound::zulu($sent[0]->valid_until))->toBe('2026-11-14 11:00');
});

it('řemeslník zvolí „ještě počkat“: čekající připomínce se posune platnost na novou lhůtu a odejde v pondělí', function () {
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetCalendarSettings(array_fill(1, 6, [['08:00', '16:00']]), Appointments::SURVEY_MINUTES, 1));
    Outbound::window($scene->company, array_fill_keys([1, 2, 3, 4, 5], [['08:00', '18:00']]) + [6 => [], 7 => []]);
    $this->travelTo(Appointments::at('2026-11-13 10:00'));
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-18 09:00'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-14 09:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    $this->travelTo(Appointments::at('2026-11-14 12:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();

    Proposals::answer($scene->company, $scene->workerId, $scene->proposals('question')[0]->id, ['option' => 'wait']);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-14 12:01');
    $roomId = (string) CompanyContext::run($scene->company->id, fn () => Room::query()->where('person_id', $scene->customerId)->value('id'));
    $held = Outbound::outgoing($scene->company, $roomId)[0];
    Outbound::dispatch('2026-11-16 08:00');

    expect(Outbound::zulu($held->valid_until))->toBe('2026-11-16 11:00')
        ->and(Outbound::zulu($held->held_until))->toBe('2026-11-16 07:00')
        ->and(Outbound::outgoing($scene->company, $roomId)[0]->status)->toBe(OutboundStatus::Sent);
});

it('odmítnutí připomínky hranicí je výsledek: firma se neodloží a druhá připomínka nevznikne', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    RecordingOutbound::$rejectWith = 'rejected_hard_limit';
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();

    $consumers = app(EventConsumers::class);
    $consumers->run();
    $consumers->run();

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(DB::connection(Connections::OWNER)->table('event_consumer_blocks')->count())->toBe(0);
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
