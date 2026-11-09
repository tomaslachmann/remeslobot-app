<?php

use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Řemeslník vidí místo realizace a jeho ověření (#867, rozhodnutí v #818): u zakázky v místnosti
 * a na kartě návrhu. Karta s termínem ukáže místo zakázky toho termínu, karta bez termínu poptávky
 * zákazníka (zakladatel 9. 11. 2026). Adresa je vždy text zákazníka; bez místa klíč v odpovědi není.
 */

const SITE_CUSTOMER_PHONE = '+420731000111';
const SITE_ADDRESS = 'Dlouhá 12, Kolín';
const OTHER_SITE_ADDRESS = 'U Hřiště 3, Kutná Hora';
const FOREIGN_SITE_ADDRESS = 'Tajná 1, Brno';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->person = People::create($this->company, 'Jana Horáková', SITE_CUSTOMER_PHONE);
    $this->room = (string) Rooms::sms($this->company, SITE_CUSTOMER_PHONE, 'Dobrý den.')->roomId;
});

/**
 * Zakázka `$jobId` tak, jak ji telefon dostane u místnosti; odpověď ověří proti kontraktu.
 *
 * @return array<string, mixed>
 */
function roomJob(mixed $test, string $jobId): array
{
    $room = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/rooms/{$test->room}")->assertOk();
    ApiContract::matches($room, 'GET', '/companies/{company}/rooms/{room}');

    return collect($room->json('jobs'))->firstWhere('id', $jobId);
}

/**
 * První karta výpisu návrhů tak, jak ji telefon dostane; odpověď ověří proti kontraktu.
 *
 * @return array<string, mixed>
 */
function firstCard(mixed $test): array
{
    return cards($test)[0];
}

/**
 * Výpis návrhů tak, jak ho telefon dostane, od nejstaršího; odpověď ověří proti kontraktu.
 *
 * @return list<array<string, mixed>>
 */
function cards(mixed $test): array
{
    return cardList($test)->json('proposals');
}

/** Odpověď výpisu návrhů, ověřená proti kontraktu. */
function cardList(mixed $test): TestResponse
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list;
}

/** Zakázka „Kuchyň“ zákazníka, už domluvená, s termínem a oznámením k němu; vrátí ID zakázky. */
function agreedJobWithAppointmentCard(mixed $test, ?string $address): string
{
    $jobId = Jobs::create($test->company, $test->person, 'Kuchyň', $address);
    Jobs::run($test->company, new AdvanceJobStatus($jobId, JobStatus::Agreed));
    $scene = new Appointments($test->company, Appointments::scene($test->company)->workerId, $test->person, $jobId);
    $appointment = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    // Výpis řadí podle času vzniku; čas v testu stojí.
    $test->travel(1)->seconds();
    Proposals::raise($test->company, 'notice', ['text' => 'Zákazník potvrdil termín.'], $appointment, subjectType: AppointmentSubject::NAME);

    return $jobId;
}

it('zakázka v místnosti ukáže adresu od zákazníka jako neověřenou', function () {
    $jobId = Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);

    expect(roomJob($this, $jobId))->toBe(['id' => $jobId, 'title' => 'Koupelna', 'site' => ['address' => SITE_ADDRESS, 'verified' => false]]);
});

it('po potvrzení nabídnutého místa je adresa ověřená a text zůstává od zákazníka', function () {
    $jobId = Jobs::create($this->company, $this->person, 'Koupelna');
    Jobs::run($this->company, new SetJobSite($jobId, SITE_ADDRESS, offeredPlaceIds: ['place-kolin']));
    Jobs::run($this->company, new SetJobSite($jobId, null, 'place-kolin'));

    expect(roomJob($this, $jobId)['site'])->toBe(['address' => SITE_ADDRESS, 'verified' => true]);
});

it('zakázka bez místa realizace klíč v odpovědi nemá', function () {
    $jobId = Jobs::create($this->company, $this->person, 'Koupelna');

    expect(roomJob($this, $jobId))->toBe(['id' => $jobId, 'title' => 'Koupelna']);
});

it('karta návrhu ukáže místa poptávek zákazníka i s ověřením, od nejstarší', function () {
    $unverified = Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    $this->travel(1)->seconds();
    $verified = Jobs::create($this->company, $this->person, 'Kuchyň');
    Jobs::run($this->company, new SetJobSite($verified, OTHER_SITE_ADDRESS, offeredPlaceIds: ['place-kutna-hora']));
    Jobs::run($this->company, new SetJobSite($verified, null, 'place-kutna-hora'));
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $this->room);

    expect(firstCard($this)['job_sites'])->toBe([
        ['id' => $unverified, 'title' => 'Koupelna', 'site' => ['address' => SITE_ADDRESS, 'verified' => false]],
        ['id' => $verified, 'title' => 'Kuchyň', 'site' => ['address' => OTHER_SITE_ADDRESS, 'verified' => true]],
    ]);
});

it('karta nenese poptávku bez místa ani zakázku, která už poptávkou není', function () {
    Jobs::create($this->company, $this->person, 'Koupelna');
    $quoted = Jobs::create($this->company, $this->person, 'Kuchyň', SITE_ADDRESS);
    Jobs::run($this->company, new AdvanceJobStatus($quoted, JobStatus::Quoted));
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $this->room);

    expect(firstCard($this))->not->toHaveKey('job_sites');
});

it('karta jiného zákazníka adresu tohoto zákazníka neukáže', function () {
    Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    People::create($this->company, 'Karel Novák', '+420731000222');
    $otherRoom = (string) Rooms::sms($this->company, '+420731000222', 'Dobrý den.')->roomId;
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $otherRoom);

    $card = firstCard($this);

    expect($card['room_id'])->toBe($otherRoom)
        ->and($card)->not->toHaveKey('job_sites');
});

it('karta termínu ukáže místo zakázky toho termínu, ne poptávky zákazníka; karta bez termínu dál poptávku', function () {
    $enquiry = Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $this->room);
    $agreed = agreedJobWithAppointmentCard($this, OTHER_SITE_ADDRESS);

    [$withoutAppointment, $withAppointment] = cards($this);

    expect($withAppointment['appointments'][0]['job'])->toBe('Kuchyň')
        ->and($withAppointment['job_sites'])->toBe([['id' => $agreed, 'title' => 'Kuchyň', 'site' => ['address' => OTHER_SITE_ADDRESS, 'verified' => false]]])
        ->and($withoutAppointment['appointments'])->toBe([])
        ->and($withoutAppointment['job_sites'])->toBe([['id' => $enquiry, 'title' => 'Koupelna', 'site' => ['address' => SITE_ADDRESS, 'verified' => false]]]);
});

it('karta termínu zakázky bez místa adresu nemá a k poptávce zákazníka se nevrátí', function () {
    Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    agreedJobWithAppointmentCard($this, null);

    $card = firstCard($this);

    expect($card['appointments'][0]['job'])->toBe('Kuchyň')
        ->and($card['room_id'])->toBe($this->room)
        ->and($card)->not->toHaveKey('job_sites');
});

it('karta srážky dvou podržení ukáže místa obou zakázek v pořadí termínů, každé jednou', function () {
    // Poptávky zákazníka by šly od nejstarší (Koupelna, Kuchyň); karta s termíny jde po termínech.
    $kept = Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    $this->travel(1)->seconds();
    $later = Jobs::create($this->company, $this->person, 'Kuchyň', OTHER_SITE_ADDRESS);
    $workerId = Appointments::scene($this->company)->workerId;
    $laterScene = new Appointments($this->company, $workerId, $this->person, $later);
    $keptScene = new Appointments($this->company, $workerId, $this->person, $kept);
    $laterId = $laterScene->held($laterScene->assistant(), Appointments::slot('2026-11-11 09:00'));
    $keptId = $keptScene->held($keptScene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $this->travel(1)->seconds();
    Proposals::raise($this->company, 'question', ['kind' => 'appointment_collision', 'version' => 1, 'appointment_id' => $laterId, 'kept_appointment_id' => $keptId, 'kept_version' => 1, 'alternatives' => []], $this->room);

    $card = firstCard($this);

    expect(array_column($card['appointments'], 'appointment_id'))->toBe([$laterId, $keptId])
        ->and($card['job_sites'])->toBe([
            ['id' => $later, 'title' => 'Kuchyň', 'site' => ['address' => OTHER_SITE_ADDRESS, 'verified' => false]],
            ['id' => $kept, 'title' => 'Koupelna', 'site' => ['address' => SITE_ADDRESS, 'verified' => false]],
        ]);
});

it('karta oznámení s nedostupným termínem nemá termín, místnost ani místo realizace', function (bool $foreign) {
    Jobs::create($this->company, $this->person, 'Koupelna', SITE_ADDRESS);
    agreedJobWithAppointmentCard($this, OTHER_SITE_ADDRESS);
    $notice = firstCard($this)['id'];
    $foreignAppointment = function (): string {
        $scene = Appointments::scene(Companies::create('Novák instalace'), '602333444');
        $job = Jobs::create($scene->company, $scene->customerId, 'Tajná zakázka', FOREIGN_SITE_ADDRESS);
        $ofJob = new Appointments($scene->company, $scene->workerId, $scene->customerId, $job);

        return $ofJob->held($ofJob->tradesman(), Appointments::slot('2026-11-11 09:00'));
    };
    $unavailable = $foreign ? $foreignAppointment() : (string) Str::uuid7();

    // Založení ověřuje subjekt. Nastavíme nedostupný odkaz až v uloženém oznámení.
    CompanyActions::run($this->company, new RunStatement('update proposals set subject_id = ? where id = ?', [$unavailable, $notice]));

    $list = cardList($this);
    $card = $list->json('proposals.0');

    expect($card['appointments'])->toBe([])
        ->and($card['room_id'])->toBeNull()
        ->and($card)->not->toHaveKey('job_sites')
        ->and($list->content())->not->toContain('Tajn');
})->with(['neexistující termín' => false, 'termín jiné firmy' => true]);
