<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\AssistantStep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Firmy;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Kontrakt;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\TestCase;

/*
 * Píšu sám (#180) přes API a skutečné odchozí zprávy (#36, šev 3): text řemeslníka jde přímo
 * přes odchozí zprávy, agenta obchází a odejde beze změny, pod jménem řemeslníka
 * (`author_kind = tradesman`), s `initiated_by = tradesman` mimo strop zahajovaných zpráv (K10).
 * Kanál vybírá řemeslník, výchozí je kanál, kterým zákazník psal naposledy.
 */

const WRITE_PATH = '/companies/{company}/rooms/{room}/messages';

/** Text s mezerami na krajích, dvojí mezerou, tabulátorem, novými řádky, NBSP, rozloženou diakritikou a emoji. */
const VERBATIM_TEXT = "  Dobrý den,\n\nv sobotu  jsem tam v 8.\tDejte vědět\u{00A0}🙂 Cafe\u{0301} \r\n ";

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a zákazník, který napsal kanálem `$channel` (v úterý 3. 11. 2026 v `$local`).
 *
 * @return array{token: string, company: Company, room: string, input: string, person: string}
 */
function writeMyselfRoom(TestCase $test, string $channel = 'sms', string $local = '2026-11-03 10:00'): array
{
    Outbound::at($local);
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Firmy::find($companyId);

    return ['token' => $token, 'company' => $company, ...Outbound::customer($company, $channel)];
}

/**
 * SMS, které zákazníkovi z {@see Outbound::customer()} odešly (bez kódu pro přihlášení řemeslníka).
 *
 * @return list<string>
 */
function writeMyselfSms(): array
{
    return array_values(array_map(fn (array $sms) => $sms['text'], array_filter(Outbound::sms(), fn (array $sms) => $sms['phone'] === '+420731000111')));
}

/**
 * Řemeslník pošle zákazníkovi text tak, jak ho posílá telefon.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function writeMyself(TestCase $test, array $room, array $body, ?string $key = null, ?string $token = null): TestResponse
{
    return $test->withToken($token ?? $room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages", $body, IdempotencyKey::header($key));
}

it('text odejde zákazníkovi beze změny ani o znak, bez oznámení AI', function () {
    $room = writeMyselfRoom($this);

    $response = writeMyself($this, $room, ['text' => VERBATIM_TEXT])->assertOk();
    Outbound::dispatch('2026-11-03 10:02');

    $sent = Outbound::message($room['company'], $response->json('id'));
    expect($response->json('body'))->toBe(VERBATIM_TEXT)
        ->and([$sent->body, $sent->status, $sent->ai_disclosure])->toBe([VERBATIM_TEXT, OutboundStatus::Sent, false])
        ->and(writeMyselfSms())->toBe([VERBATIM_TEXT]);
    Kontrakt::odpovida($response, 'POST', WRITE_PATH);
});

it('zpráva je v historii pod řemeslníkem osobně, s kanálem a stavem', function () {
    $room = writeMyselfRoom($this);

    $written = writeMyself($this, $room, ['text' => 'V sobotu jsem tam v 8.'])->assertOk()->json();
    $history = $this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages")->json('messages');

    expect($written)->toMatchArray(['author_kind' => 'tradesman', 'author_person_id' => null, 'author_name' => null, 'channel' => 'sms', 'status' => 'queued'])
        ->and(end($history))->toBe($written);
});

it('zpráva nese initiated_by tradesman, tiché hodiny ji nedrží a deník ji parťákovi nepřipíše', function () {
    $room = writeMyselfRoom($this, local: '2026-11-03 23:30');

    $id = writeMyself($this, $room, ['text' => 'Zítra v 8.'])->assertOk()->json('id');
    Outbound::dispatch('2026-11-03 23:32');

    $message = Outbound::message($room['company'], $id);
    expect([$message->initiated_by, $message->held_until, $message->status])->toBe([InitiatedBy::Tradesman, null, OutboundStatus::Sent])
        ->and(array_filter(Outbound::steps($room['company']), fn (AssistantStep $step) => ($step->result['message_id'] ?? null) === $id))->toBe([]);
});

it('do stropu zahajovaných zpráv se nepočítá: po třech zprávách parťáka odejde i čtvrtá od řemeslníka', function () {
    $room = writeMyselfRoom($this);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:02');

    $id = writeMyself($this, $room, ['text' => 'Ještě jednou já.'])->assertOk()->json('id');
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($room['company'], $id)->status)->toBe(OutboundStatus::Sent)
        ->and(writeMyselfSms())->toHaveCount(4);
});

it('zprávy řemeslníka parťákovi strop neubírají ani mu neřeknou za něj, že je AI', function () {
    $room = writeMyselfRoom($this);
    foreach (range(1, 3) as $n) {
        writeMyself($this, $room, ['text' => "Moje zpráva {$n}."])->assertOk();
    }
    Outbound::dispatch('2026-11-03 10:02');

    $assistant = array_map(fn () => Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 3));
    Outbound::dispatch('2026-11-03 10:04');

    $sent = array_map(fn (RoomMessage $message) => Outbound::message($room['company'], $message->id), $assistant);
    expect(array_map(fn (RoomMessage $message) => $message->status, $sent))->toBe([OutboundStatus::Sent, OutboundStatus::Sent, OutboundStatus::Sent])
        ->and($sent[0]->ai_disclosure)->toBeTrue();
});

it('kanál vybírá řemeslník, bez volby jde kanálem, kterým zákazník psal naposledy', function () {
    $room = writeMyselfRoom($this);
    Outbound::write($room['company'], $room, 'storefront');

    $default = writeMyself($this, $room, ['text' => 'Výchozí kanál.'])->assertOk();
    $chosen = writeMyself($this, $room, ['text' => 'Pošlu mailem.', 'channel' => 'email'])->assertOk();

    expect([$default->json('channel'), $chosen->json('channel')])->toBe(['storefront', 'email'])
        ->and($this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")->json('reply_channel'))->toBe('storefront');
});

it('na hovor jde bez volby SMS, kanál hovoru je odmítnutí', function () {
    $room = writeMyselfRoom($this, 'phone');

    $default = writeMyself($this, $room, ['text' => 'Volal jste, ozvu se.'])->assertOk();
    $call = writeMyself($this, $room, ['text' => 'Zavolám.', 'channel' => 'phone'])->assertUnprocessable();

    expect($default->json('channel'))->toBe('sms')
        ->and($call->json('code'))->toBe('spoken_in_call');
    Kontrakt::odpovida($call, 'POST', WRITE_PATH);
});

it('v režimu „mluvím jen já“ zpráva řemeslníka odejde', function () {
    $room = writeMyselfRoom($this);
    Outbound::silent($room['company'], $room['person']);

    $id = writeMyself($this, $room, ['text' => 'Píšu sám.'])->assertOk()->json('id');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($room['company'], $id)->status)->toBe(OutboundStatus::Sent);
});

it('opakování se stejným klíčem zprávu nepošle znovu a vrátí tutéž', function () {
    $room = writeMyselfRoom($this);
    $key = (string) Str::uuid7();

    $first = writeMyself($this, $room, ['text' => 'Jen jednou.'], $key)->assertOk()->json();
    $second = writeMyself($this, $room, ['text' => 'Jen jednou.'], $key)->assertOk()->json();
    Outbound::dispatch('2026-11-03 10:02');

    expect($second)->toBe($first)
        ->and(Outbound::outgoing($room['company'], $room['room']))->toHaveCount(1)
        ->and(writeMyselfSms())->toHaveCount(1);
});

it('bez klíče, bez textu nebo s neznámým kanálem je chyba ověření', function (array $body, bool $keyed) {
    $room = writeMyselfRoom($this);
    $request = $this->withToken($room['token']);
    $url = "/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages";

    ($keyed ? $request->postJson($url, $body, IdempotencyKey::header()) : $request->postJson($url, $body))->assertUnprocessable();
    expect(Outbound::outgoing($room['company'], $room['room']))->toBe([]);
})->with([
    'bez klíče' => [['text' => 'Ahoj.'], false],
    'bez textu' => [[], true],
    'jen mezery' => [['text' => "  \n "], true],
    'moc dlouhý' => [['text' => str_repeat('a', 10001)], true],
    'neznámý kanál' => [['text' => 'Ahoj.', 'channel' => 'fax'], true],
]);

it('firma A s ID místnosti firmy B i člen bez přiřazení dostanou 404 a nic neodejde', function () {
    $mine = writeMyselfRoom($this);
    $foreign = writeMyselfRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Firmy::clen($mine['company'], $member, 'member');

    writeMyself($this, ['token' => $mine['token'], 'company' => $mine['company'], 'room' => $foreign['room']], ['text' => 'Cizí.'])->assertNotFound();
    writeMyself($this, $foreign, ['text' => 'Cizí firma.'], token: $mine['token'])->assertNotFound();
    writeMyself($this, $mine, ['text' => 'Člen.'], token: $memberToken)->assertNotFound();

    expect(Outbound::outgoing($mine['company'], $mine['room']))->toBe([])
        ->and(Outbound::outgoing($foreign['company'], $foreign['room']))->toBe([]);
});

it('pod jménem řemeslníka píše jen řemeslník, parťák ani za něj ne', function (Closure $actor) {
    $room = writeMyselfRoom($this);

    expect(fn () => app(TradesmanMessages::class)->write($actor($room['company']), $room['room'], 'Za řemeslníka.', null, 'test:'.Str::uuid7()))
        ->toThrow(LogicException::class);
})->with([
    'parťák' => [fn (Company $company) => Actor::assistant($company->id)],
    'parťák za uživatele' => [fn (Company $company) => Actor::assistantFor($company->id, Outbound::tradesman($company)->id ?? '')],
]);

it('první zpráva parťáka po zprávě řemeslníka v témž kanálu oznámení AI nese', function () {
    $room = writeMyselfRoom($this);
    writeMyself($this, $room, ['text' => 'Píšu sám.'])->assertOk();
    Outbound::dispatch('2026-11-03 10:02');

    $handoff = Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new HandoffTemplate, InitiatedBy::Reply));
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($room['company'], $handoff->id)->ai_disclosure)->toBeTrue();
});
