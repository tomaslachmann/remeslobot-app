<?php

use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\People;
use Tests\TestCase;

/*
 * „Napsat“ v profilu člověka (#1992, zakladatel 13. 12. 2026: „Tlačítko i přes Báru“): místnost člověka s kontaktem se
 * založí při prvním otevření a „Píšu sám“ v ní pak jde na zapsaný kontakt, i když člověk nikdy nenapsal.
 */

const PERSON_ROOM_PATH = '/companies/{company}/people/{person}/room';

/** @return TestResponse<Response> */
function openPersonRoomApi(TestCase $test, string $token, string $company, string $person, ?string $key = null): TestResponse
{
    return $test->withToken($token)->postJson("/api/companies/{$company}/people/{$person}/room", [], IdempotencyKey::header($key));
}

it('člověku s kontaktem založí místnost, opakování vrátí tutéž a místnost jde přečíst', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $person = People::create($company, 'Lucie Černá', '+420777111222');

    $first = openPersonRoomApi($this, $token, $companyId, $person, (string) Str::uuid7())->assertOk();
    $again = openPersonRoomApi($this, $token, $companyId, $person)->assertOk();
    $room = $this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$first->json('room_id')}")->assertOk();

    expect($again->json('room_id'))->toBe($first->json('room_id'))
        ->and($room->json('channels'))->toBe(['sms'])
        ->and($room->json('reply_channel'))->toBe('sms');
    ApiContract::matches($first, 'POST', PERSON_ROOM_PATH);
});

it('člověk bez kontaktu a bez místnosti je odmítnutí no_contact, místnost nevznikne', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $person = (string) People::run($company, new CreatePerson('Karel Dvořák', roles: [PersonRole::Customer]))->data['person_id'];

    $response = openPersonRoomApi($this, $token, $companyId, $person)->assertUnprocessable();

    expect($response->json('code'))->toBe('no_contact');
});

it('neznámý člověk je 404', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);

    openPersonRoomApi($this, $token, $companyId, (string) Str::uuid7())->assertNotFound();
});

it('člověk jiné firmy je 404', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    ['company' => $otherId] = CompanyDetailsApi::owner($this);
    $foreign = People::create(Companies::find($otherId), 'Lucie Černá', '+420777111222');

    openPersonRoomApi($this, $token, $companyId, $foreign)->assertNotFound();
});
