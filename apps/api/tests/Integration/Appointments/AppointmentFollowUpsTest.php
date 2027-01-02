<?php

use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Řádky tabulky testů #27, jejichž výsledek vzniká z logu událostí: srážka dvou podržení (otázku kód
 * nezaloží, #352 část 4a), otázka řemeslníkovi, když zákazník nepotvrdil, a věta o změně od zákazníka.
 * Připomínku zákazníkovi i oznámení řemeslníkovi posílá myšlení (#231, `WatcherConfirmReminderTest`,
 * `WatcherAppointmentNoticeTest`); kód sám oznámení nezakládá. Konzumenti vidí jen commitnuté události, proto bez obalující transakce.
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

it('srážka dvou podržení: otázku řemeslníkovi kód nezaloží, domluva dřívějšího pozdější uvolní bez oznámení', function () {
    $novak = Appointments::scene();
    $dvorak = $novak->otherCustomer();
    $kept = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $later = $dvorak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));

    runAppointmentConsumers();
    runAppointmentConsumers();

    // Řešení srážky navrhne myšlení kartou `collision_resolution` (#352, část 4a), ne konzument logu.
    expect($novak->proposals('question'))->toBe([]);

    Appointments::ok($novak->confirm($novak->tradesman(), $kept));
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

it('zákazník nepotvrdil: kód sám nic nepřipomene (rozhoduje myšlení, #231), po lhůtě otázka „Uvolnit, nebo ještě počkat?“', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect(RecordingOutbound::$sent)->toBe([])
        ->and($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and($scene->proposals('question'))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    runAppointmentConsumers();
    $questions = $scene->proposals('question');

    expect($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->payload)->toEqual(['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $scene->load($id)->version, 'stays_held' => true])
        ->and(RecordingOutbound::$sent)->toBe([]);

    Proposals::answer($scene->company, $scene->workerId, $questions[0]->id, ['option' => 'release']);
    runAppointmentConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Released)
        ->and($scene->load($id)->end_reason?->value)->toBe('released');
});

it('řemeslník odpoví „ještě počkat“: lhůta se jednou prodlouží, pak se termín uvolní sám s oznámením a bez druhé otázky', function () {
    $scene = Appointments::releasing();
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

    $scene->allowAppointments();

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
        ->and($scene->proposals('notice'))->toBe([])
        ->and($scene->changeTexts())->toBe([[$id, 'Zákazník termín nepotvrdil, uvolnil se.']]);
});

it('přesun, kterému lhůtu ukončí začátek původního termínu: uvolní se bez otázky a věta řekne, že platí původní', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    // Úterý 14:00: běžná lhůta přesunu je středa 12:00, rozhodne začátek původního termínu, středa 9:00.
    $this->travelTo(Appointments::at('2026-11-10 14:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-13 09:00'))));
    $this->travelTo(Appointments::at('2026-11-11 08:59'));
    Appointments::timers();
    expect($scene->load($moved)->state)->toBe(AppointmentState::AwaitingCustomer);

    // Jediný běh časovače: lhůta už uplynula začátkem původního termínu, nový ještě nezačal. Uvolní se hned,
    // bez mezikroku s otázkou, na kterou by nešlo odpovědět.
    $this->travelTo(Appointments::at('2026-11-11 09:00'));
    Appointments::timers();
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect($scene->load($moved)->state)->toBe(AppointmentState::Released)
        ->and($scene->events('appointment.unconfirmed'))->toBe([])
        ->and($scene->load($moved)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->proposals('question'))->toBe([])
        ->and(array_slice($scene->changeTexts(), -1))->toBe([[$moved, 'Zákazník nový čas nepotvrdil, tak se uvolnil. Platí původní termín.']]);
});

it('otázka k přesunu bez odpovědi: začátkem původního termínu se přesun uvolní a otázka stáhne', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-10 14:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-13 09:00'))));
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    runAppointmentConsumers();
    $question = $scene->proposals('question')[0]->id;

    $this->travelTo(Appointments::at('2026-11-10 14:00'));
    Appointments::timers();
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect($scene->load($moved)->end_reason?->value)->toBe('unconfirmed')
        ->and($scene->load($original)->state)->toBe(AppointmentState::Agreed)
        ->and(Proposals::load($scene->company, $question)->status)->toBe(ProposalStatus::Withdrawn);
});

it('zákazník přes odkaz zruší domluvený termín: složka má větu pro řemeslníka, kód oznámení nezaloží', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    Appointments::ok($scene->cancel($scene->customer(), $id));
    runAppointmentConsumers();
    runAppointmentConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Cancelled)
        ->and($scene->proposals('notice'))->toBe([])
        ->and(array_slice($scene->changeTexts(), -1))->toBe([[$id, 'Zákazník zrušil domluvený termín.']]);
});

it('zákazník přes odkaz přesune domluvený termín: složka má větu o přesunu, původní zůstává domluvený', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 10:00'))));
    runAppointmentConsumers();

    expect($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->load($moved)->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($scene->proposals('notice'))->toBe([])
        ->and(array_slice($scene->changeTexts(), -1))->toBe([[$moved, 'Zákazník chce domluvený termín přesunout. Původní termín platí, dokud přesun nepotvrdíš.']]);
});

it('změna od řemeslníka větu pro řemeslníka nemá', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->decline($scene->customer(), $id));
    $other = $scene->held($scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Appointments::ok($scene->confirm($scene->customer(), $other));
    Appointments::ok($scene->cancel($scene->tradesman(), $other));

    expect(array_column($scene->changeTexts(), 1))->toBe([
        'Zákazník nabídnutý termín odmítl.',
        'Zákazník potvrdil termín: ve čtvrtek 12. listopadu v 9:00.',
    ]);
});
