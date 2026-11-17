<?php

use App\Domain\Company\Company;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Mluvím jen já (#182) přes API: řemeslník v místnosti zapne a vypne, že parťák zákazníkovi sám
 * neodpovídá. Režim patří člověku místnosti (`persons.reply_mode`, #36); co v něm zákazník dostane,
 * hlídají testy tahu (`SilentReplyCardTest`) a odchozích zpráv.
 */

const REPLY_MODE_PATH = '/companies/{company}/rooms/{room}/reply-mode';

afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a zákazník, který napsal SMS.
 *
 * @return array{token: string, company: Company, room: string, person: string}
 */
function replyModeRoom(TestCase $test): array
{
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    ['room' => $room, 'person' => $person] = Outbound::customer($company, 'sms');

    return ['token' => $token, 'company' => $company, 'room' => $room, 'person' => $person];
}

/**
 * Přepnutí tak, jak ho posílá telefon.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function replyModeSet(TestCase $test, string $token, Company $company, string $room, array $body, ?string $key = null): TestResponse
{
    return $test->withToken($token)->putJson("/api/companies/{$company->id}/rooms/{$room}/reply-mode", $body, IdempotencyKey::header($key));
}

/** @return list<array{type: string, aggregate_id: string, payload: mixed}> */
function replyModeEvents(Company $company): array
{
    return array_values(array_filter(People::events($company), fn (array $event) => $event['type'] === 'person.reply_mode_changed'));
}

it('řemeslník zapne a vypne „mluvím jen já“; místnost ukazuje režim a každá změna je událost', function () {
    ['token' => $token, 'company' => $company, 'room' => $room, 'person' => $person] = replyModeRoom($this);

    expect($this->withToken($token)->getJson("/api/companies/{$company->id}/rooms/{$room}")->assertOk()->json('reply_mode'))->toBe('normal');

    $silent = replyModeSet($this, $token, $company, $room, ['reply_mode' => 'silent'])->assertOk();
    ApiContract::matches($silent, 'PUT', REPLY_MODE_PATH);

    expect($silent->json('id'))->toBe($room)
        ->and($silent->json('reply_mode'))->toBe('silent')
        ->and($silent->json('person.id'))->toBe($person)
        ->and($this->withToken($token)->getJson("/api/companies/{$company->id}/rooms/{$room}")->json('reply_mode'))->toBe('silent');

    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'normal'])->assertOk()->assertJsonPath('reply_mode', 'normal');
    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'normal'])->assertOk()->assertJsonPath('reply_mode', 'normal');

    expect(replyModeEvents($company))->toBe([
        ['type' => 'person.reply_mode_changed', 'aggregate_id' => $person, 'payload' => ['reply_mode' => 'silent']],
        ['type' => 'person.reply_mode_changed', 'aggregate_id' => $person, 'payload' => ['reply_mode' => 'normal']],
    ]);
});

it('opakovaný požadavek se stejným klíčem režim nezmění podruhé a vrátí místnost', function () {
    ['token' => $token, 'company' => $company, 'room' => $room] = replyModeRoom($this);
    $key = (string) Str::uuid7();

    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'silent'], $key)->assertOk();
    $replayed = replyModeSet($this, $token, $company, $room, ['reply_mode' => 'silent'], $key)->assertOk();

    expect($replayed->json('reply_mode'))->toBe('silent')
        ->and(replyModeEvents($company))->toHaveCount(1);
});

it('místnost bez člověka režim nemá a neznámý režim je chyba validace', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $hidden = (string) Rooms::hiddenCall($company, 'call-1')->roomId;
    ['room' => $room] = Outbound::customer($company, 'sms');

    $refused = replyModeSet($this, $token, $company, $hidden, ['reply_mode' => 'silent'])->assertUnprocessable()->assertJsonPath('code', 'room_without_person');
    ApiContract::matches($refused, 'PUT', REPLY_MODE_PATH);

    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'quiet'])->assertUnprocessable()->assertJsonValidationErrors('reply_mode');
    replyModeSet($this, $token, $company, $room, [])->assertUnprocessable()->assertJsonValidationErrors('reply_mode');

    expect($this->withToken($token)->getJson("/api/companies/{$company->id}/rooms/{$hidden}")->json('reply_mode'))->toBeNull()
        ->and(replyModeEvents($company))->toBe([]);
});
