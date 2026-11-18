<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\TestCase;

/*
 * „Ráno v …“ u „Píšu sám“ (#465, rozhodnutí zakladatele 16. 11. 2026, varianta B): mezi 22:00
 * a 06:00 času firmy nabídne místnost vedle „Poslat“ druhou volbu (`morning_at`, začátek okna
 * zpráv firmy). Zpráva s volbou čeká jako držená tichými hodinami (`held_until`) a do té doby
 * jde vrátit; výchozí zůstává „Poslat“. Výchozí okno firmy je Po–Pá 8–18, 3. 11. 2026 je úterý.
 */

afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a zákazník, který napsal kanálem `$channel` (místní čas firmy `$local`).
 *
 * @return array{token: string, company: Company, room: string, input: string, person: string}
 */
function morningRoom(TestCase $test, string $local, string $channel = 'sms'): array
{
    Outbound::at($local);
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);

    return ['token' => $token, 'company' => $company = Companies::find($companyId), ...Outbound::customer($company, $channel)];
}

/**
 * `morning_at` místnosti, jak ho vidí mobil; `chybí`, když ho odpověď nemá.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 */
function morningOffered(TestCase $test, array $room): mixed
{
    $shown = $test->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")->assertOk();
    ApiContract::matches($shown, 'GET', '/companies/{company}/rooms/{room}');

    $body = (array) $shown->json();

    return array_key_exists('morning_at', $body) ? $body['morning_at'] : 'chybí';
}

/**
 * Řemeslník pošle text, jak ho posílá telefon.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function morningWrite(TestCase $test, array $room, array $body, ?string $key = null): TestResponse
{
    return $test->withToken($room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages", $body, IdempotencyKey::header($key));
}

/**
 * Okno zpráv firmy: Po–Pá (a v sobotu, když `$saturday`) v úseku `$range`, v neděli zavřeno.
 *
 * @param  array{string, string}  $range
 * @return array<int, list<array{string, string}>>
 */
function morningWeek(array $range, bool $saturday): array
{
    return [1 => [$range], 2 => [$range], 3 => [$range], 4 => [$range], 5 => [$range], 6 => $saturday ? [$range] : [], 7 => []];
}

/** @return list<string> SMS, které zákazníkovi odešly */
function morningSms(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

it('v noci nabídne ráno na začátek okna zpráv firmy, přes den ne', function (string $local, string $morning) {
    expect(morningOffered($this, morningRoom($this, $local)))->toBe($morning);
})->with([
    've 23:30 na středu 8:00' => ['2026-11-03 23:30', '2026-11-04T07:00:00.000000Z'],
    've 22:00 už je noc' => ['2026-11-03 22:00', '2026-11-04T07:00:00.000000Z'],
    'v 5:30 na téže ráno 8:00' => ['2026-11-04 05:30', '2026-11-04T07:00:00.000000Z'],
    'v pátek ve 23:00 na pondělí 8:00' => ['2026-11-06 23:00', '2026-11-09T07:00:00.000000Z'],
    'v 6:00 už ne' => ['2026-11-04 06:00', 'chybí'],
    've 21:59 ještě ne' => ['2026-11-03 21:59', 'chybí'],
    'v poledne ne' => ['2026-11-03 12:00', 'chybí'],
]);

it('noc i ráno počítá podle pásma a okna firmy', function (string $local, Closure $setup, string $morning) {
    $room = morningRoom($this, $local);
    $setup($room['company']);

    expect(morningOffered($this, $room))->toBe($morning);
})->with([
    // Pražský čas na hodinách testu; 23:30 v Londýně je 0:30 v Praze, 21:30 v Londýně je 22:30 v Praze.
    'Londýn ve 23:30 na 8:00 londýnského času' => ['2026-11-04 00:30', fn (Company $company) => CompanyActions::run($company, new SetRawTimezone('Europe/London')), '2026-11-04T08:00:00.000000Z'],
    'Londýn ve 21:30 ještě ne, i když v Praze je noc' => ['2026-11-03 22:30', fn (Company $company) => CompanyActions::run($company, new SetRawTimezone('Europe/London')), 'chybí'],
    'okno od 5:00: ráno až ve zdi v 6:00' => ['2026-11-03 23:30', fn (Company $company) => Outbound::window($company, morningWeek(['05:00', '18:00'], saturday: false)), '2026-11-04T05:00:00.000000Z'],
    'sobotní okno: z pátku v noci sobota 8:00' => ['2026-11-06 23:00', fn (Company $company) => Outbound::window($company, morningWeek(['08:00', '18:00'], saturday: true)), '2026-11-07T07:00:00.000000Z'],
]);

it('firma s vypnutým oknem zpráv ráno nenabídne a volbu odmítne', function () {
    $room = morningRoom($this, '2026-11-03 23:30');
    Outbound::window($room['company'], []);

    $response = morningWrite($this, $room, ['text' => 'Zítra v 8.', 'morning' => true])->assertUnprocessable();

    expect(morningOffered($this, $room))->toBe('chybí')
        ->and($response->json('code'))->toBe('initiation_closed')
        ->and(Outbound::outgoing($room['company'], $room['room']))->toBe([]);
});

it('zpráva na ráno čeká do začátku okna a pak odejde jednou beze změny', function () {
    $room = morningRoom($this, '2026-11-03 23:30');

    $written = morningWrite($this, $room, ['text' => 'Zítra v 8.', 'morning' => true])->assertCreated();
    ApiContract::matches($written, 'POST', '/companies/{company}/rooms/{room}/messages');
    Outbound::dispatch('2026-11-04 07:59');
    $waiting = Outbound::message($room['company'], $written->json('id'));
    $sentBefore = morningSms();
    Outbound::dispatch('2026-11-04 08:00');
    Outbound::dispatch('2026-11-04 08:01');

    expect($written->json())->toMatchArray(['status' => 'queued', 'undo_until' => '2026-11-04T07:00:00.000000Z', 'author_kind' => 'tradesman'])
        ->and([$waiting->status, Outbound::zulu($waiting->held_until)])->toBe([OutboundStatus::Queued, '2026-11-04 07:00'])
        ->and($sentBefore)->toBe([])
        ->and(Outbound::message($room['company'], $written->json('id'))->status)->toBe(OutboundStatus::Sent)
        ->and(morningSms())->toBe(['Zítra v 8.']);
});

it('výchozí zůstává Poslat: bez volby odejde zpráva i v noci hned', function (array $body) {
    $room = morningRoom($this, '2026-11-03 23:30');

    $id = morningWrite($this, $room, ['text' => 'Hned.', ...$body])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 23:32');

    expect(Outbound::message($room['company'], $id)->held_until)->toBeNull()
        ->and(morningSms())->toBe(['Hned.']);
})->with([
    'bez pole' => [[]],
    'morning false' => [['morning' => false]],
]);

it('zprávu na ráno jde do té doby vrátit a ráno neodejde', function (string $channel) {
    $room = morningRoom($this, '2026-11-03 23:30', $channel);
    $id = morningWrite($this, $room, ['text' => 'Zítra v 8.', 'morning' => true])->assertCreated()->json('id');

    Outbound::at('2026-11-04 03:00');
    $undone = $this->withToken($room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages/{$id}/undo", [], IdempotencyKey::header())
        ->assertOk();
    Outbound::dispatch('2026-11-04 08:00');

    expect($undone->json('status'))->toBe('undone')
        ->and(Outbound::message($room['company'], $id)->status)->toBe(OutboundStatus::Undone)
        ->and(morningSms())->toBe([]);
})->with(['sms', 'storefront']);

it('výlohou má zpráva na ráno lhůtu na vrácení, i když výloha okno na vrácení nemá', function () {
    $room = morningRoom($this, '2026-11-03 23:30', 'storefront');

    $written = morningWrite($this, $room, ['text' => 'Zítra v 8.', 'morning' => true])->assertCreated();
    $now = morningWrite($this, $room, ['text' => 'Hned.'])->assertCreated();

    expect($written->json('undo_until'))->toBe('2026-11-04T07:00:00.000000Z')
        ->and($now->json('undo_until'))->toBeNull();
});

it('když je okno zpráv firmy otevřené, volba ráno nečeká a zpráva jde jako Poslat', function () {
    $room = morningRoom($this, '2026-11-03 10:00');

    $id = morningWrite($this, $room, ['text' => 'Hned.', 'morning' => true])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($room['company'], $id)->held_until)->toBeNull()
        ->and(morningSms())->toBe(['Hned.']);
});

it('volba ráno je jen ano, nebo ne', function () {
    $room = morningRoom($this, '2026-11-03 23:30');

    morningWrite($this, $room, ['text' => 'Zítra v 8.', 'morning' => 'ráno'])->assertUnprocessable()->assertJsonValidationErrors('morning');

    expect(Outbound::outgoing($room['company'], $room['room']))->toBe([]);
});

it('stejný klíč s jinou volbou ráno je konflikt a zpráva zůstane jedna, jak byla', function (array $first, array $second) {
    $room = morningRoom($this, '2026-11-03 23:30');
    $key = (string) Str::uuid7();

    $sent = morningWrite($this, $room, ['text' => 'Zítra v 8.', ...$first], $key)->assertCreated();
    $again = morningWrite($this, $room, ['text' => 'Zítra v 8.', ...$second], $key)->assertUnprocessable();

    ApiContract::matches($again, 'POST', '/companies/{company}/rooms/{room}/messages');
    expect($again->json('code'))->toBe('idempotency_key_reused')
        ->and(array_map(fn ($message) => $message->id, Outbound::outgoing($room['company'], $room['room'])))->toBe([$sent->json('id')]);
})->with([
    'nejdřív Poslat, pak ráno' => [[], ['morning' => true]],
    'nejdřív ráno, pak Poslat' => [['morning' => true], []],
]);

it('stejný klíč se stejnou volbou vrátí tutéž zprávu', function (array $choice) {
    $room = morningRoom($this, '2026-11-03 23:30');
    $key = (string) Str::uuid7();

    $first = morningWrite($this, $room, ['text' => 'Zítra v 8.', ...$choice], $key)->assertCreated()->json();

    expect(morningWrite($this, $room, ['text' => 'Zítra v 8.', ...$choice], $key)->assertCreated()->json())->toBe($first)
        ->and(Outbound::outgoing($room['company'], $room['room']))->toHaveCount(1);
})->with([
    'ráno' => [['morning' => true]],
    'Poslat' => [[]],
    'Poslat s false' => [['morning' => false]],
]);
