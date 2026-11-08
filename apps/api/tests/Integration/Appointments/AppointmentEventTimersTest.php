<?php

use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Timers\HoldExpiring\HoldExpiring;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Support\Time\Timezone;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Časovače termínu jako události (#229): `appointment.hold_expiring` jen zapíše událost, zprávu
 * pošle až (do #231 dočasný) konzument; lhůta brzy ráno posune událost na začátek posledního
 * otevřeného okna; domluvený termín 10 minut po konci zapíše `appointment.ended`. Konzumenti vidí
 * jen commitnuté události, proto bez obalující transakce. „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    RecordingOutbound::reset();
});

it('časovač lhůty jen zapíše appointment.hold_expiring, připomínku pošle až konzument', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    Appointments::timers();

    expect(array_column($scene->events('appointment.hold_expiring'), 'aggregate_id'))->toBe([$id])
        ->and(RecordingOutbound::$sent)->toBe([]);

    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(RecordingOutbound::$sent)->toHaveCount(1);
});

it('lhůta brzy ráno: appointment.hold_expiring přijde na začátku posledního otevřeného okna před ní', function () {
    // Pátek 19:00 nabídne pondělí 8:00: lhůta je začátek termínu, okno ráno v pondělí otevře až
    // v 8:00, poslední otevřené okno před ní je neděle 8–18 (okno připomínky i o víkendu).
    $this->travelTo(Appointments::at('2026-11-13 19:00'));
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-16 08:00'));

    expect($scene->load($id)->hold_expires_at?->equalTo(Appointments::at('2026-11-16 08:00')))->toBeTrue()
        ->and($scene->load($id)->timer)->toBe('hold_expiring')
        ->and($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-15 08:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-15 08:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('plánovač doběhne pozdě a okno do lhůty už neotevře: appointment.hold_expiring ani připomínka nevznikne', function () {
    // Pátek 19:00 nabídne pondělí 8:00, událost patří na neděli 8:00. Plánovač ale poprvé běží
    // v neděli v 19:00: okno je zavřené a další otevře až s lhůtou, připomínka by nestihla odejít.
    $this->travelTo(Appointments::at('2026-11-13 19:00'));
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-16 08:00'));

    $this->travelTo(Appointments::at('2026-11-15 19:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and($scene->load($id)->reminded_at)->toBeNull()
        ->and($scene->load($id)->timer)->toBe('escalate_unconfirmed');
});

it('posun čekajícího termínu počítá okamžik připomínky proti času posunu', function () {
    // Pondělí 10:00 nabídne středu 9:00 (lhůta úterý 12:00, připomínka úterý 9:00). Plánovač do
    // posunu neběžel. Úterý 13:00 posun na středu 7:00: nová lhůta je středa 7:00 a poslední okno
    // před ní začalo v úterý v 8:00, tedy před posunem.
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    expect($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-10 09:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-10 13:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-11 07:00')));

    expect($scene->load($id)->timer)->toBe('hold_expiring')
        ->and($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-11 07:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-11 06:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-11 07:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('poslední okno začalo už před nabídkou: appointment.hold_expiring ani připomínka nevznikne', function () {
    // Pondělí 10:00 nabídne úterý 7:00: lhůta je začátek termínu, okno v úterý otevře až v 8:00 a
    // poslední okno před ní (pondělí 8–18) začalo před nabídkou: připomínka se nedělá, časovač
    // doběhne ve lhůtě a jen naplánuje eskalaci (manažer 8. 11. 2026 k review #684).
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-10 07:00'));

    expect($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-10 07:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-09 10:01'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-10 07:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and($scene->load($id)->reminded_at)->toBeNull()
        ->and($scene->load($id)->timer)->toBe('escalate_unconfirmed');
});

it('nabídka na dnešek: okamžik připomínky už nastal, appointment.hold_expiring ani zpráva nevznikne', function () {
    // Pondělí 10:00 nabídne 12:00 téhož dne: „3 h před lhůtou“ je 9:00, tedy už před nabídkou
    // (manažer 8. 11. 2026 k #684).
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-09 12:00'));

    expect($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-09 12:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-09 10:01'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-09 12:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and($scene->load($id)->reminded_at)->toBeNull()
        ->and($scene->load($id)->timer)->toBe('escalate_unconfirmed');
});

it('nabídka na dnešek s dost velkým odstupem: připomínka zůstává 3 h před lhůtou', function () {
    // Pondělí 10:00 nabídne 18:00 téhož dne: okamžik připomínky 15:00 ještě nenastal.
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-09 18:00'));

    expect($scene->load($id)->timer_at?->equalTo(Appointments::at('2026-11-09 15:00')))->toBeTrue();

    $this->travelTo(Appointments::at('2026-11-09 14:59'));
    Appointments::timers();
    expect($scene->events('appointment.hold_expiring'))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-09 15:00'));
    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect($scene->events('appointment.hold_expiring'))->toHaveCount(1)
        ->and(RecordingOutbound::$sent)->toHaveCount(1);
});

it('připomínka odchází ve stejném okně, se kterým počítá časovač lhůty', function () {
    $template = new ReminderTemplate(Appointments::slot('2026-11-11 09:00'), Timezone::fromName('Europe/Prague'));

    expect($template->sendWindow())->toBe(HoldExpiring::WINDOW);
});

it('domluvený termín 10 minut po konci zapíše appointment.ended a stav nemění', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-11 10:09'));
    Appointments::timers();
    expect($scene->events('appointment.ended'))->toBe([]);

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    Appointments::timers();
    Appointments::timers();

    expect($scene->events('appointment.ended'))->toHaveCount(1)
        ->and($scene->events('appointment.ended')[0]['payload'])->toBe(['job_id' => $scene->jobId])
        ->and($scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and($scene->load($id)->timer)->toBeNull();
});

it('zrušený termín appointment.ended nezapíše', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->cancel($scene->customer(), $id));

    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    Appointments::timers();

    expect($scene->events('appointment.ended'))->toBe([]);
});

it('přesunutý domluvený termín: appointment.ended zapíše jen náhradní termín po svém konci', function () {
    $scene = Appointments::scene();
    $original = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $original, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($scene->confirm($scene->customer(), $moved));

    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    Appointments::timers();
    $this->travelTo(Appointments::at('2026-11-12 12:00'));
    Appointments::timers();
    Appointments::timers();

    expect(array_column($scene->events('appointment.ended'), 'aggregate_id'))->toBe([$moved]);
});
