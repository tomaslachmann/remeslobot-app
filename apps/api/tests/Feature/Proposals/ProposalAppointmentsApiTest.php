<?php

use App\Domain\Calendar\AppointmentKind;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Šev 1 (#614): výpis návrhů řekne kdo a kdy. Otevřený návrh nese termíny, na které odkazuje, ve
 * tvaru termínu z bloku kalendáře; `payload` zůstává, jak byl uložen.
 */

const LIST_PATH = '/companies/{company}/proposals';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($this->companyId));
    $this->room = Proposals::room($this->scene->company);
});

/**
 * Založí otázku k termínu; vrátí její obsah.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function appointmentQuestion(mixed $test, string $kind, array $fields): array
{
    $payload = ['kind' => $kind, 'version' => 1, ...$fields];
    // Výpis řadí podle času vzniku; čas v testu stojí.
    $test->travel(1)->seconds();
    Proposals::raise($test->scene->company, 'question', $payload, $test->room);

    return $payload;
}

/** @return array<string, mixed> */
function collisionFields(string $appointment, string $kept): array
{
    return ['appointment_id' => $appointment, 'kept_appointment_id' => $kept, 'kept_version' => 1, 'alternatives' => []];
}

/** Termín jiné firmy se zakázkou „Tajná zakázka“; vrátí jeho ID. */
function foreignAppointment(): string
{
    $foreign = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $job = Jobs::create($foreign->company, $foreign->customerId, 'Tajná zakázka');
    $scene = new Appointments($foreign->company, $foreign->workerId, $foreign->customerId, $job);

    return $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
}

/** Výpis návrhů tak, jak ho čte telefon; ověří ho proti kontraktu. */
function listedProposals(mixed $test): mixed
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', LIST_PATH);

    return $list;
}

it('otázka k termínu řekne kdo, kdy a jaká zakázka, v pásmu firmy a s nezměněným obsahem', function (string $kind) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $payload = appointmentQuestion($this, $kind, ['appointment_id' => $id]);

    $proposal = listedProposals($this)->json('proposals.0');

    expect($proposal['appointments'])->toBe([[
        'appointment_id' => $id,
        'start' => '2026-11-11T09:00:00+01:00',
        'end' => '2026-11-11T10:00:00+01:00',
        'kind' => 'survey',
        'state' => 'awaiting_customer',
        'customer' => null,
        'job' => 'Koupelna Nováková',
    ]])->and($proposal['payload'])->toEqualCanonicalizing($payload);
})->with(['appointment_request', 'appointment_unconfirmed']);

it('oznámení nese termín ze subjektu a zachová uložený obsah', function () {
    $person = People::create($this->scene->company, 'Jana Horáková', '+420 731 000 111');
    $job = Jobs::create($this->scene->company, $person, 'Oprava koupelny');
    $scene = new Appointments($this->scene->company, $this->scene->workerId, $person, $job);
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $payload = ['text' => 'Zákazník potvrdil termín.'];
    Proposals::id(Proposals::raise($scene->company, 'notice', $payload, $id, subjectType: AppointmentSubject::NAME));

    $proposal = listedProposals($this)->json('proposals.0');

    expect($proposal['appointments'])->toBe([[
        'appointment_id' => $id,
        'start' => '2026-11-11T09:00:00+01:00',
        'end' => '2026-11-11T10:00:00+01:00',
        'kind' => 'survey',
        'state' => 'awaiting_customer',
        'customer' => 'Jana Horáková',
        'job' => 'Oprava koupelny',
    ]])->and($proposal['payload'])->toBe($payload);
});

it('oznámení s nedostupným termínem zůstane ve výpisu bez termínu', function (bool $foreign) {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $payload = ['text' => 'Zákazník potvrdil termín.'];
    $notice = Proposals::id(Proposals::raise($this->scene->company, 'notice', $payload, $id, subjectType: AppointmentSubject::NAME));

    $unavailable = $foreign ? foreignAppointment() : (string) Str::uuid7();

    // Založení ověřuje subjekt. Nastavíme nedostupný odkaz až v uloženém oznámení.
    CompanyActions::run($this->scene->company, new RunStatement('update proposals set subject_id = ? where id = ?', [$unavailable, $notice]));

    $list = listedProposals($this);

    expect($list->json('proposals.0.appointments'))->toBe([])
        ->and($list->json('proposals.0.payload'))->toBe($payload)
        ->and($list->content())->not->toContain('Tajná zakázka');
})->with(['neexistující termín' => false, 'termín jiné firmy' => true]);

it('oznámení s jiným subjektem nebere jeho ID jako termín', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $notice = Proposals::id(Proposals::raise($this->scene->company, 'notice', ['text' => 'Novák zaplatil.'], $this->room));

    // Založení ověřuje subjekt. ID existujícího termínu dostane oznámení k místnosti až v uloženém návrhu.
    CompanyActions::run($this->scene->company, new RunStatement('update proposals set subject_id = ? where id = ?', [$id, $notice]));

    expect(listedProposals($this)->json('proposals.0.appointments'))->toBe([]);
});

it('čas je v pásmu firmy, ne v UTC ani v Praze', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    CompanyActions::run($this->scene->company, new SetRawTimezone('America/New_York'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);

    expect(listedProposals($this)->json('proposals.0.appointments.0.start'))->toBe('2026-11-11T03:00:00-05:00');
});

it('nese celé i krátké jméno zákazníka, když ho člověk má', function () {
    $person = People::create($this->scene->company, 'Jana Horáková', '+420 731 000 111');
    People::run($this->scene->company, new RecordPersonNameForms($person, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $scene = new Appointments($this->scene->company, $this->scene->workerId, $person, Jobs::create($this->scene->company, $person));
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);

    $appointment = listedProposals($this)->json('proposals.0.appointments.0');

    expect($appointment['customer'])->toBe('Jana Horáková')->and($appointment['customer_short'])->toBe('Horáková');
});

it('srážka nese oba termíny', function (string $kind) {
    $later = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $kept = $this->scene->otherCustomer()->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    appointmentQuestion($this, $kind, collisionFields($later, $kept));

    expect(listedProposals($this)->json('proposals.0.appointments.*.appointment_id'))->toBe([$later, $kept]);
})->with(['appointment_collision', 'appointment_offer_collision']);

it('vícedenní termín je jedna položka od začátku první části do konce poslední', function () {
    $id = Appointments::id($this->scene->hold($this->scene->tradesman(), [
        Appointments::slot('2026-11-11 08:00', 480),
        Appointments::slot('2026-11-12 08:00', 480),
        Appointments::slot('2026-11-13 08:00', 240),
    ], AppointmentKind::Work));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);

    $appointments = listedProposals($this)->json('proposals.0.appointments');

    expect($appointments)->toHaveCount(1)
        ->and($appointments[0]['start'])->toBe('2026-11-11T08:00:00+01:00')
        ->and($appointments[0]['end'])->toBe('2026-11-13T12:00:00+01:00')
        ->and($appointments[0]['kind'])->toBe('work');
});

it('uvolněný termín zůstává se svým stavem', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($this->scene->release($this->scene->tradesman(), $id));
    appointmentQuestion($this, 'appointment_unconfirmed', ['appointment_id' => $id]);

    expect(listedProposals($this)->json('proposals.0.appointments.0.state'))->toBe('released');
});

it('návrh bez termínu má prázdný seznam, i když jiný návrh ve výpisu termín má', function () {
    Proposals::raise($this->scene->company, 'notice', ['text' => 'Novák zaplatil.'], $this->room);
    $this->travel(1)->seconds();
    Proposals::question($this->scene->company, $this->room);
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);

    $list = listedProposals($this);

    expect($list->json('proposals.0.appointments'))->toBe([])
        ->and($list->json('proposals.1.appointments'))->toBe([])
        ->and($list->json('proposals.2.appointments.0.appointment_id'))->toBe($id)
        ->and($list->content())->toContain('"appointments":[]');
});

it('termín, který neexistuje, v seznamu chybí a výpis nespadne', function () {
    $kept = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => (string) Str::uuid7()]);
    appointmentQuestion($this, 'appointment_collision', collisionFields((string) Str::uuid7(), $kept));

    $list = listedProposals($this);

    expect($list->json('proposals.0.appointments'))->toBe([])
        ->and($list->json('proposals.1.appointments.*.appointment_id'))->toBe([$kept]);
});

it('firma nevidí cizí termín ani s jeho ID v obsahu návrhu', function () {
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => foreignAppointment()]);

    $list = listedProposals($this);

    expect($list->json('proposals.0.appointments'))->toBe([])
        ->and($list->content())->not->toContain('Tajná zakázka');
});

it('ID termínu velkými písmeny najde stejný termín', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => strtoupper($id)]);

    expect(listedProposals($this)->json('proposals.0.appointments.0.appointment_id'))->toBe($id);
});

it('stejný termín ve dvou návrzích i srážka sama se sebou dají termín jednou na návrh', function () {
    $id = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);
    appointmentQuestion($this, 'appointment_collision', collisionFields($id, $id));

    $list = listedProposals($this);

    expect($list->json('proposals.0.appointments'))->toHaveCount(1)
        ->and($list->json('proposals.1.appointments'))->toHaveCount(1);
});

it('počet dotazů nezávisí na počtu návrhů s termínem', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/proposals")->assertOk();

        return count(DB::getQueryLog());
    };
    $question = function (string $day): void {
        $id = $this->scene->held($this->scene->tradesman(), Appointments::slot("{$day} 09:00"));
        appointmentQuestion($this, 'appointment_request', ['appointment_id' => $id]);
    };
    $question('2026-11-11');
    $one = $queries();
    foreach (['2026-11-12', '2026-11-13', '2026-11-16'] as $day) {
        $question($day);
    }

    expect($queries())->toBe($one)
        ->and(listedProposals($this)->json('proposals.*.appointments.0.start'))->toHaveCount(4);
});
