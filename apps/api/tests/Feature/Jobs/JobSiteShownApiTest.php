<?php

use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\JobStatus;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Řemeslník vidí místo realizace a jeho ověření (#867, rozhodnutí v #818): u zakázky v místnosti
 * a na kartě návrhu k poptávce. Adresa je vždy text zákazníka; bez místa klíč v odpovědi není.
 */

const SITE_CUSTOMER_PHONE = '+420731000111';
const SITE_ADDRESS = 'Dlouhá 12, Kolín';

beforeEach(function () {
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
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return $list->json('proposals.0');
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
    Jobs::run($this->company, new SetJobSite($verified, 'U Hřiště 3, Kutná Hora', offeredPlaceIds: ['place-kutna-hora']));
    Jobs::run($this->company, new SetJobSite($verified, null, 'place-kutna-hora'));
    Proposals::raise($this->company, 'notice', ['text' => 'Hotovo.'], $this->room);

    expect(firstCard($this)['job_sites'])->toBe([
        ['id' => $unverified, 'title' => 'Koupelna', 'site' => ['address' => SITE_ADDRESS, 'verified' => false]],
        ['id' => $verified, 'title' => 'Kuchyň', 'site' => ['address' => 'U Hřiště 3, Kutná Hora', 'verified' => true]],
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
