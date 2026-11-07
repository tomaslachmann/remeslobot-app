<?php

use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Appointments as DomainAppointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Rooms;

/*
 * Pravidla termínu mimo tabulku testů: co automat a kalendář odmítnou, části vícedenní práce,
 * idempotence a události bez osobních údajů. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('odmítne krok, který automat v tomto stavu nedovolí', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $result = $scene->confirm($scene->customer(), $id);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => 'transition_not_allowed', 'command' => 'confirm', 'state' => 'awaiting_tradesman'])
        ->and($scene->decline($scene->customer(), $id)->data['code'])->toBe('transition_not_allowed')
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingTradesman);
});

it('druhý přesun téhož domluveného termínu, dokud první čeká, odmítne', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 09:00'))));

    $result = $scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-13 09:00'));

    expect($result->data)->toMatchArray(['code' => 'reschedule_pending', 'appointment_id' => $moved]);
});

it('čas z kalendáře musí ležet ve volném okně a mít délku zaměření', function (string $start, int $minutes, string $code) {
    $scene = Appointments::scene();

    $result = $scene->hold($scene->customer(), Appointments::slot($start, $minutes));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe($code);
})->with([
    'jiná délka než zaměření' => ['2026-11-11 09:00', 30, 'invalid_length'],
    'mimo pracovní dobu' => ['2026-11-11 15:30', 60, 'time_not_free'],
    'o víkendu' => ['2026-11-14 09:00', 60, 'time_not_free'],
]);

it('čas s uloženým obsazením nebo nepřítomností parťák ani zákazník nepodrží', function (string $table, array $row, string $actor) {
    $scene = Appointments::scene();
    $scene->calendarRow($table, $row);

    $result = $scene->hold($scene->{$actor}(), Appointments::slot('2026-11-11 09:00'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'])->toBe('time_not_free')
        ->and(CompanyActions::count($scene->company, 'appointments'))->toBe(0);
})->with([
    'obsazení' => ['busy_times', ['source' => 'said', 'during' => '[2026-11-11 09:00+01,2026-11-11 10:00+01)']],
    'nepřítomnost' => ['absences', ['state' => 'active', 'during' => '[2026-11-11,2026-11-12)']],
])->with(['parťák' => 'assistant', 'zákazník' => 'customer']);

it('bez nastaveného kalendáře nejde podržet nic', function () {
    $bare = Companies::create('Bez kalendáře');
    $worker = Companies::user();
    Companies::addMember($bare, $worker);
    $customer = (string) Rooms::sms($bare, '777999888')->senderPersonId;
    $empty = new Appointments($bare, $worker->id, $customer, Jobs::create($bare, $customer));

    $result = $empty->hold($empty->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect($result->data['code'])->toBe('calendar_not_configured')
        ->and(CompanyActions::count($bare, 'appointments'))->toBe(0);
});

it('zaměření je jeden úsek, práce má část na každý den', function () {
    $scene = Appointments::scene();
    $days = [Appointments::slot('2026-11-16 08:00', 480), Appointments::slot('2026-11-17 08:00', 480)];

    $survey = $scene->hold($scene->tradesman(), $days);
    $work = Appointments::id($scene->hold($scene->tradesman(), $days, AppointmentKind::Work));

    expect($survey->data['code'])->toBe('invalid_times')
        ->and(CompanyContext::run($scene->company->id, fn () => $scene->load($work)->days()->pluck('local_date')->all()))->toBe(['2026-11-16', '2026-11-17']);
});

it('úsek přes půlnoc a překrývající se úseky odmítne', function (array $during) {
    $scene = Appointments::scene();

    expect($scene->hold($scene->tradesman(), $during, AppointmentKind::Work)->data['code'])->toBe('invalid_times');
})->with([
    'přes půlnoc' => [[Appointments::slot('2026-11-16 22:00', 180)]],
    'překryv' => [[Appointments::slot('2026-11-16 08:00', 120), Appointments::slot('2026-11-16 09:00', 60)]],
]);

it('opakovaný příkaz se stejným klíčem vrátí uložený výsledek a druhý termín nezaloží', function () {
    $scene = Appointments::scene();
    $hold = fn () => app(DomainAppointments::class)->hold($scene->assistant(), $scene->jobId, $scene->workerId, AppointmentKind::Survey, [Appointments::slot('2026-11-11 09:00')], 'turn:hold:1');

    $first = $hold();
    $second = $hold();

    expect($second->replayed)->toBeTrue()
        ->and($second->data['appointment_id'])->toBe($first->data['appointment_id'])
        ->and(CompanyActions::count($scene->company, 'appointments'))->toBe(1);
});

it('události termínu nenesou osobní údaje zákazníka', function () {
    $scene = Appointments::scene(phone: '777123456');
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 09:00')));
    Appointments::ok($scene->cancel($scene->customer(), $id));

    expect($scene->events())->toContainNoPersonalData(['777123456', 'Dobrý den, kape mi baterie.']);
});
