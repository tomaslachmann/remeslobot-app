<?php

use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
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
 * @return array{token: string, company: Company, room: string, person: string, user: string}
 */
function replyModeRoom(TestCase $test): array
{
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);
    ['room' => $room, 'person' => $person] = Outbound::customer($company, 'sms');

    return ['token' => $token, 'company' => $company, 'room' => $room, 'person' => $person, 'user' => $user->id];
}

/** Verze člověka `$person` (`persons.version`). */
function replyModeVersion(Company $company, string $person): int
{
    return CompanyContext::run($company->id, fn () => Person::query()->findOrFail($person)->version);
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

/** @return list<array{aggregate_id: string, payload: mixed, actor_kind: string, actor_id: string|null}> události změny režimu s aktérem */
function replyModeEvents(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'person.reply_mode_changed')->orderBy('seq')
        ->get(['aggregate_id', 'payload', 'actor_kind', 'actor_id'])
        ->map(fn (object $event) => ['aggregate_id' => $event->aggregate_id, 'payload' => json_decode($event->payload, true), 'actor_kind' => $event->actor_kind, 'actor_id' => $event->actor_id])
        ->all());
}

it('řemeslník zapne a vypne „mluvím jen já“; místnost ukazuje režim, každá změna posune verzi a je událostí řemeslníka', function () {
    ['token' => $token, 'company' => $company, 'room' => $room, 'person' => $person, 'user' => $user] = replyModeRoom($this);
    $version = replyModeVersion($company, $person);

    expect($this->withToken($token)->getJson("/api/companies/{$company->id}/rooms/{$room}")->assertOk()->json('reply_mode'))->toBe('normal');

    $silent = replyModeSet($this, $token, $company, $room, ['reply_mode' => 'silent'])->assertOk();
    ApiContract::matches($silent, 'PUT', REPLY_MODE_PATH);

    expect($silent->json('id'))->toBe($room)
        ->and($silent->json('reply_mode'))->toBe('silent')
        ->and($silent->json('person.id'))->toBe($person)
        ->and($this->withToken($token)->getJson("/api/companies/{$company->id}/rooms/{$room}")->json('reply_mode'))->toBe('silent')
        ->and(replyModeVersion($company, $person))->toBe($version + 1);

    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'normal'])->assertOk()->assertJsonPath('reply_mode', 'normal');
    expect(replyModeVersion($company, $person))->toBe($version + 2);
    replyModeSet($this, $token, $company, $room, ['reply_mode' => 'normal'])->assertOk()->assertJsonPath('reply_mode', 'normal');

    $tradesman = ['actor_kind' => 'tradesman', 'actor_id' => $user];
    expect(replyModeVersion($company, $person))->toBe($version + 2)
        ->and(replyModeEvents($company))->toBe([
            ['aggregate_id' => $person, 'payload' => ['reply_mode' => 'silent'], ...$tradesman],
            ['aggregate_id' => $person, 'payload' => ['reply_mode' => 'normal'], ...$tradesman],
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
