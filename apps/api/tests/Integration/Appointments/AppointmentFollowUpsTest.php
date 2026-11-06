<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\MessageTemplate;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Řádky tabulky testů #27, jejichž výsledek vzniká z logu událostí: otázky řemeslníkovi
 * (srážka dvou podržení, zákazník nepotvrdil), oznámení o změně od zákazníka (push) a jediná
 * připomínka zákazníkovi. Konzumenti vidí jen commitnuté události, proto bez obalující transakce.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta na potvrzení úterý 10. 11. 12:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    RecordingOutbound::reset();
});

function runAppointmentConsumers(): void
{
    app(EventConsumers::class)->run();
}

it('srážka dvou podržení: vznikne otázka řemeslníkovi s návrhem řešení a dvěma jinými časy', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $kept = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $later = $dvorak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));

    runAppointmentConsumers();
    runAppointmentConsumers();
    $questions = $novak->proposals('question');

    expect($questions)->toHaveCount(1)
        ->and($questions[0]->subject_id)->toBe($later)
        ->and($questions[0]->payload)->toEqual([
            'kind' => 'appointment_collision',
            'appointment_id' => $later,
            'version' => 1,
            'kept_appointment_id' => $kept,
            'kept_version' => 1,
            // Po lhůtě (úterý 12:00), mimo sporný čas, nejvýš jeden za den.
            'alternatives' => [
                ['starts_at' => Appointments::at('2026-11-10 12:00')->utc()->toIso8601String(), 'ends_at' => Appointments::at('2026-11-10 13:00')->utc()->toIso8601String()],
                ['starts_at' => Appointments::at('2026-11-11 08:00')->utc()->toIso8601String(), 'ends_at' => Appointments::at('2026-11-11 09:00')->utc()->toIso8601String()],
            ],
        ]);

    Proposals::answer($novak->company, $novak->workerId, $questions[0]->id, ['option' => 'accept']);
    runAppointmentConsumers();
    runAppointmentConsumers();

    // Podržení, které prohrálo, se uvolní hned (zakladatel 3. 11. 2026, bod 8); událost je podnět
    // pro myslící tah (ADR 0044) a oznámení řemeslníkovi nemá, srážku rozhodl on.
    expect($novak->load($kept)->state)->toBe(AppointmentState::Agreed)
        ->and($novak->load($later)->state)->toBe(AppointmentState::Released)
        ->and($novak->load($later)->end_reason?->value)->toBe('lost_collision')
        ->and(array_column(array_values(array_filter($novak->events('appointment.released'), fn (array $event) => $event['aggregate_id'] === $later)), 'payload'))
        ->toBe([['job_id' => $dvorak->jobId, 'reason' => 'lost_collision']])
        ->and($novak->proposals('notice'))->toBe([]);
});

it('zákazník nepotvrdil: jedna připomínka v okně zahajovaných zpráv, po lhůtě otázka „Uvolnit, nebo ještě počkat?“', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::$sent[0]['message']->initiatedBy)->toBe(InitiatedBy::Assistant)
        ->and(RecordingOutbound::$sent[0]['message']->content)->toBeInstanceOf(MessageTemplate::class)
        ->and($scene->proposals('question'))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    runAppointmentConsumers();
    $questions = $scene->proposals('question');

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->payload)->toEqual(['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $scene->load($id)->version])
        ->and(RecordingOutbound::$sent)->toHaveCount(1);

    Proposals::answer($scene->company, $scene->workerId, $questions[0]->id, ['option' => 'release']);
    runAppointmentConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('released');
});

it('zákazník bez místnosti: připomínka se neodešle a konzument firmu neodloží', function () {
    $scene = Appointments::scene();
    $customer = People::create($scene->company, 'Jan Novák', '777999888');
    $withoutRoom = new Appointments($scene->company, $scene->workerId, $customer, Jobs::create($scene->company, $customer));
    $id = $withoutRoom->held($withoutRoom->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    expect(array_column($withoutRoom->events('appointment.reminded'), 'aggregate_id'))->toBe([$id]);

    runAppointmentConsumers();

    expect(RecordingOutbound::$sent)->toBe([])
        ->and(array_column(app(EventConsumers::class)->blocked(), 'consumer'))->not->toContain('appointments.customer_reminders');
});

it('řemeslník odpoví „ještě počkat“: lhůta se jednou prodlouží, pak se termín uvolní sám s oznámením a bez druhé otázky', function () {
    $scene = Appointments::scene();
    // Nabídnuto v pondělí 10:00 na čtvrtek 9:00: lhůta úterý 12:00. Odpověď v úterý 12:00 ji
    // prodlouží do 12:00 dalšího pracovního dne, středy (dočasné do myšlení Báry).
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    runAppointmentConsumers();

    Proposals::answer($scene->company, $scene->workerId, $scene->proposals('question')[0]->id, ['option' => 'wait']);
    runAppointmentConsumers();
    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-11 11:59'));
    Appointments::timers();
    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer);

    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    Appointments::timers();
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->proposals('question'))->toHaveCount(1)
        ->and(array_column(array_map(fn ($notice) => $notice->payload, $scene->proposals('notice')), 'text'))
        ->toBe(['Zákazník termín nepotvrdil, uvolnil se.']);
});

it('zákazník přes odkaz zruší domluvený termín: řemeslník dostane oznámení', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    runAppointmentConsumers();
    $before = count($scene->proposals('notice'));

    Appointments::ok($scene->cancel($scene->customer(), $id));
    runAppointmentConsumers();
    runAppointmentConsumers();
    $notices = array_slice($scene->proposals('notice'), $before);

    expect($scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->subject_id)->toBe($id)
        ->and($notices[0]->payload)->toBe(['text' => 'Zákazník zrušil domluvený termín.']);
});

it('zákazník přes odkaz přesune domluvený termín: řemeslník dostane oznámení, původní zůstává domluvený', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    runAppointmentConsumers();
    $before = count($scene->proposals('notice'));

    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 10:00'))));
    runAppointmentConsumers();
    $notices = array_slice($scene->proposals('notice'), $before);

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($notices)->toHaveCount(1)
        ->and($notices[0]->subject_id)->toBe($moved);
});

it('změna od řemeslníka oznámení řemeslníkovi nemá', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->decline($scene->customer(), $id));
    $other = $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($scene->confirm($scene->customer(), $other));
    Appointments::ok($scene->cancel($scene->tradesman(), $other));

    runAppointmentConsumers();

    expect(array_column(array_map(fn ($notice) => $notice->payload, $scene->proposals('notice')), 'text'))->toBe([
        'Zákazník nabídnutý termín odmítl.',
        'Zákazník potvrdil termín.',
    ]);
});
