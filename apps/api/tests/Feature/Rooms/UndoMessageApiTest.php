<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\TestCase;

/*
 * Vrátit čekající zprávu (#464) přes API a skutečné odchozí zprávy (#36, šev 3): řemeslník
 * zastaví zprávu, která ještě čeká ve frontě, dřív, než ji dispečer vezme. Historie u čekající
 * zprávy mailem a SMS, a u zprávy držené tichými hodinami v každém kanálu, říká, do kdy to jde
 * (`undo_until`).
 */

const UNDO_PATH = '/companies/{company}/rooms/{room}/messages/{message}/undo';

afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a zákazník, který napsal kanálem `$channel` (v úterý 3. 11. 2026 v `$local`).
 *
 * @return array{token: string, company: Company, room: string, input: string, person: string}
 */
function undoRoom(TestCase $test, string $channel = 'sms', string $local = '2026-11-03 10:00'): array
{
    Outbound::at($local);
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);

    return ['token' => $token, 'company' => $company, ...Outbound::customer($company, $channel)];
}

/**
 * Řemeslník napíše zákazníkovi sám (#180); vrátí zprávu, jak ji vrátilo API.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @return array<string, mixed>
 */
function undoWritten(TestCase $test, array $room, string $text): array
{
    return $test->withToken($room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages", ['text' => $text], IdempotencyKey::header())
        ->assertCreated()->json();
}

/**
 * Řemeslník ťukne „Vrátit“ tak, jak to posílá telefon.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @return TestResponse<Response>
 */
function undoTap(TestCase $test, array $room, string $messageId, ?string $key = null, ?string $token = null, ?string $companyId = null): TestResponse
{
    $company = $companyId ?? $room['company']->id;

    return $test->withToken($token ?? $room['token'])
        ->postJson("/api/companies/{$company}/rooms/{$room['room']}/messages/{$messageId}/undo", [], IdempotencyKey::header($key));
}

/**
 * Historie místnosti, jak ji vidí mobil.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @return list<array<string, mixed>>
 */
function undoHistory(TestCase $test, array $room): array
{
    $history = $test->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages")->assertOk();
    ApiContract::matches($history, 'GET', '/companies/{company}/rooms/{room}/messages');

    return $history->json('messages');
}

/** Odchozí zpráva řemeslníka zapsaná přímo do tabulky ve stavu `$status`; vrátí její ID. */
function undoStoredMessage(Company $company, string $roomId, string $status, string $channel = 'sms'): string
{
    $id = (string) Str::uuid7();
    People::run($company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $roomId, 'direction' => 'outbound', 'author_kind' => 'tradesman',
        'channel' => $channel, 'body' => $status, 'status' => $status, 'initiated_by' => 'tradesman', 'dispatch_after' => now()->addMinute(),
        'local_date' => '2026-11-03', 'send_window' => CompanyWindow::NAME,
    ]));

    return $id;
}

/**
 * SMS, které zákazníkovi z {@see Outbound::customer()} odešly (bez kódu pro přihlášení řemeslníka).
 *
 * @return list<string>
 */
function undoSms(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

it('řemeslník vrátí čekající SMS před undo_until: neodejde, je vrácená a z historie zmizí', function () {
    $room = undoRoom($this);
    $written = undoWritten($this, $room, 'V sobotu jsem tam v 8.');

    Outbound::at('2026-11-03 10:00:59');
    $response = undoTap($this, $room, $written['id'])->assertOk();
    Outbound::dispatch('2026-11-03 10:02');

    ApiContract::matches($response, 'POST', UNDO_PATH);
    expect($written['undo_until'])->toBe('2026-11-03T09:01:00.000000Z')
        ->and($response->json())->toMatchArray(['id' => $written['id'], 'author_kind' => 'tradesman', 'body' => 'V sobotu jsem tam v 8.', 'status' => 'undone', 'undo_until' => null])
        ->and(Outbound::message($room['company'], $written['id'])->status)->toBe(OutboundStatus::Undone)
        ->and(undoSms())->toBe([])
        ->and(array_column(undoHistory($this, $room), 'id'))->not->toContain($written['id']);
});

it('schválenou odpověď parťáka vrátí řemeslník stejně a dostane její text', function () {
    $room = undoRoom($this);
    $proposal = Proposals::approval($room['company'], $room['room'], ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se zítra.'], 'reply_to_input_id' => $room['input'],
    ]]);
    $reply = new ApprovedReply($proposal, ['text' => 'Ozvu se zítra.'], Proposals::tradesman($room['company']));
    $message = Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], $reply, InitiatedBy::Reply, $room['input']));

    $response = undoTap($this, $room, $message->id)->assertOk();
    Outbound::dispatch('2026-11-03 10:02');

    expect($response->json())->toMatchArray(['author_kind' => 'assistant', 'body' => 'Ozvu se zítra.', 'status' => 'undone'])
        ->and(undoSms())->toBe([]);
});

it('zprávu, kterou dispečer už vzal, vrátit nejde (422 already_dispatched)', function () {
    $room = undoRoom($this);
    $written = undoWritten($this, $room, 'Už to letí.');
    Outbound::dispatch('2026-11-03 10:02');

    $refused = undoTap($this, $room, $written['id'])->assertUnprocessable();

    ApiContract::matches($refused, 'POST', UNDO_PATH);
    expect($refused->json('code'))->toBe('already_dispatched')
        ->and(Outbound::message($room['company'], $written['id'])->status)->toBe(OutboundStatus::Sent)
        ->and(undoSms())->toBe(['Už to letí.']);
});

it('odmítnutí podle stavu zprávy je 422 s kódem a stav se nemění', function (string $status, string $code) {
    $room = undoRoom($this);
    $id = undoStoredMessage($room['company'], $room['room'], $status);

    expect(undoTap($this, $room, $id)->assertUnprocessable()->json('code'))->toBe($code)
        ->and(Outbound::message($room['company'], $id)->status?->value)->toBe($status);
})->with([
    'odesílá se' => ['dispatching', 'already_dispatched'],
    'nevíme, jestli odešla' => ['unknown', 'already_dispatched'],
    'doručená' => ['delivered', 'already_dispatched'],
    'stažená' => ['withdrawn', 'not_queued'],
    'nedoručená' => ['failed', 'not_queued'],
]);

it('příchozí zprávu zákazníka vrátit nejde (422 not_queued)', function () {
    $room = undoRoom($this);

    expect(undoTap($this, $room, $room['input'])->assertUnprocessable()->json('code'))->toBe('not_queued');
});

it('opakování se stejným klíčem vrátí totéž, klíč jiné zprávy je odmítnutí', function () {
    $room = undoRoom($this);
    $first = undoWritten($this, $room, 'První.');
    $second = undoWritten($this, $room, 'Druhá.');
    $key = (string) Str::uuid7();

    $undone = undoTap($this, $room, $first['id'], $key)->assertOk()->json();
    $again = undoTap($this, $room, $first['id'], $key)->assertOk()->json();
    $reused = undoTap($this, $room, $second['id'], $key)->assertUnprocessable();

    expect($again)->toBe($undone)
        ->and($reused->json('code'))->toBe('idempotency_key_reused')
        ->and(Outbound::message($room['company'], $second['id'])->status)->toBe(OutboundStatus::Queued);
});

it('zpráva jiné místnosti, neexistující zpráva, cizí firma dostanou 404 a nic se nevrátí', function () {
    $room = undoRoom($this);
    $mine = undoWritten($this, $room, 'Moje.');
    $elsewhere = Outbound::customer($room['company'], 'sms', '+420777123456');
    $other = undoStoredMessage($room['company'], $elsewhere['room'], 'queued');
    $foreign = undoRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');

    undoTap($this, $room, $other)->assertNotFound();
    undoTap($this, $room, (string) Str::uuid7())->assertNotFound();
    undoTap($this, $room, $mine['id'], token: $foreign['token'], companyId: $foreign['company']->id)->assertNotFound();
    undoTap($this, $room, $other, token: $memberToken)->assertNotFound();

    expect([Outbound::message($room['company'], $mine['id'])->status, Outbound::message($room['company'], $other)->status])
        ->toBe([OutboundStatus::Queued, OutboundStatus::Queued]);
});

it('aktivní člen vrátí čekající zprávu vlastníka', function () {
    $room = undoRoom($this);
    $message = undoWritten($this, $room, 'Od vlastníka.');
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');

    undoTap($this, $room, $message['id'], token: $memberToken)->assertOk()->assertJsonPath('status', 'undone');

    expect(Outbound::message($room['company'], $message['id'])->status)->toBe(OutboundStatus::Undone);
});

it('čekající zpráva mailem a SMS nese undo_until, výloha a odeslaná null', function () {
    $room = undoRoom($this);
    $sms = undoWritten($this, $room, 'SMS.')['id'];
    $email = Outbound::customer($room['company'], 'email', '+420777123456');
    $mail = Outbound::queued($room['company'], Outbound::send($room['company'], $email['room'], new ReminderTemplate, InitiatedBy::Reply))->id;
    $storefront = undoStoredMessage($room['company'], $room['room'], 'queued', 'storefront');
    $sent = undoStoredMessage($room['company'], $room['room'], 'sent');

    $untils = array_column(undoHistory($this, $room), 'undo_until', 'id');
    $mailUntil = array_column(undoHistory($this, ['token' => $room['token'], 'company' => $room['company'], 'room' => $email['room']]), 'undo_until', 'id');

    expect([$untils[$sms], $mailUntil[$mail], $untils[$storefront], $untils[$sent], $untils[$room['input']]])
        ->toBe(['2026-11-03T09:01:00.000000Z', '2026-11-03T09:01:00.000000Z', null, null, null]);
});

it('zpráva Báry držená tichými hodinami má undo_until jejich konec v každém kanálu, i výlohou, a jde vrátit', function (string $channel) {
    $room = undoRoom($this, $channel, '2026-11-03 20:00');
    $held = Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant));

    $message = collect(undoHistory($this, $room))->firstWhere('id', $held->id);
    $undone = undoTap($this, $room, $held->id)->assertOk();

    expect(Outbound::zulu($held->held_until))->toBe('2026-11-04 07:00')
        ->and($message['undo_until'] ?? null)->toBe('2026-11-04T07:00:00.000000Z')
        ->and($undone->json('status'))->toBe('undone');
})->with(['sms', 'storefront']);

it('když okno na vrácení skončí až po tichých hodinách, je undo_until konec okna', function () {
    // Zařazeno v 07:59:30, tiché hodiny drží do 08:00, minuta na vrácení běží do 08:00:30.
    $room = undoRoom($this, local: '2026-11-04 07:59:30');
    $held = Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant));

    $message = collect(undoHistory($this, $room))->firstWhere('id', $held->id);

    expect([$held->held_until?->utc()->format('H:i:s'), $held->dispatch_after?->utc()->format('H:i:s')])->toBe(['07:00:00', '07:00:30'])
        ->and($message['undo_until'] ?? null)->toBe('2026-11-04T07:00:30.000000Z');
});
