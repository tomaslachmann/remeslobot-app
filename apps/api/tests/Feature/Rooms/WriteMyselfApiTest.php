<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanText;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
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
    $company = Companies::find($companyId);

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
 * Nabídka kanálů místnosti, jak ji vidí mobil.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @return array{channels: mixed, reply_channel: mixed}
 */
function writeMyselfOffer(TestCase $test, array $room): array
{
    $shown = $test->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")->assertOk();
    ApiContract::matches($shown, 'GET', '/companies/{company}/rooms/{room}');

    return ['channels' => $shown->json('channels'), 'reply_channel' => $shown->json('reply_channel')];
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

    $response = writeMyself($this, $room, ['text' => VERBATIM_TEXT])->assertCreated();
    Outbound::dispatch('2026-11-03 10:02');

    $sent = Outbound::message($room['company'], $response->json('id'));
    expect($response->json('body'))->toBe(VERBATIM_TEXT)
        ->and([$sent->body, $sent->status, $sent->ai_disclosure])->toBe([VERBATIM_TEXT, OutboundStatus::Sent, false])
        ->and(writeMyselfSms())->toBe([VERBATIM_TEXT]);
    ApiContract::matches($response, 'POST', WRITE_PATH);
});

it('zpráva je v historii pod řemeslníkem osobně, s kanálem a stavem', function () {
    $room = writeMyselfRoom($this);

    $written = writeMyself($this, $room, ['text' => 'V sobotu jsem tam v 8.'])->assertCreated()->json();
    $history = $this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages")->json('messages');

    expect($written)->toMatchArray(['author_kind' => 'tradesman', 'author_person_id' => null, 'author_name' => null, 'channel' => 'sms', 'status' => 'queued'])
        ->and(end($history))->toBe($written);
});

it('zpráva nese initiated_by tradesman a tiché hodiny ji nedrží', function () {
    $room = writeMyselfRoom($this, local: '2026-11-03 23:30');

    $id = writeMyself($this, $room, ['text' => 'Zítra v 8.'])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 23:32');

    $message = Outbound::message($room['company'], $id);
    expect([$message->initiated_by, $message->held_until, $message->status])->toBe([InitiatedBy::Tradesman, null, OutboundStatus::Sent]);
});

it('do stropu zahajovaných zpráv se nepočítá: po třech zprávách parťáka odejde i čtvrtá od řemeslníka', function () {
    $room = writeMyselfRoom($this);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:02');

    $id = writeMyself($this, $room, ['text' => 'Ještě jednou já.'])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($room['company'], $id)->status)->toBe(OutboundStatus::Sent)
        ->and(writeMyselfSms())->toHaveCount(4);
});

it('zprávy řemeslníka parťákovi strop neubírají ani mu neřeknou za něj, že je AI', function () {
    $room = writeMyselfRoom($this);
    foreach (range(1, 3) as $n) {
        writeMyself($this, $room, ['text' => "Moje zpráva {$n}."])->assertCreated();
    }
    Outbound::dispatch('2026-11-03 10:02');

    $assistant = array_map(fn () => Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 3));
    Outbound::dispatch('2026-11-03 10:04');

    $sent = array_map(fn (RoomMessage $message) => Outbound::message($room['company'], $message->id), $assistant);
    expect(array_map(fn (RoomMessage $message) => $message->status, $sent))->toBe([OutboundStatus::Sent, OutboundStatus::Sent, OutboundStatus::Sent])
        ->and($sent[0]->ai_disclosure)->toBeTrue();
});

it('kanál vybírá řemeslník z nabídky, bez volby jde kanálem, kterým zákazník psal naposledy', function () {
    $room = writeMyselfRoom($this);
    Outbound::write($room['company'], $room, 'storefront');

    $default = writeMyself($this, $room, ['text' => 'Výchozí kanál.'])->assertCreated();
    $chosen = writeMyself($this, $room, ['text' => 'Pošlu SMS.', 'channel' => 'sms'])->assertCreated();

    expect([$default->json('channel'), $chosen->json('channel')])->toBe(['storefront', 'sms'])
        ->and(writeMyselfOffer($this, $room))->toBe(['channels' => ['storefront', 'sms'], 'reply_channel' => 'storefront']);
});

it('sdílení ani e-mail bez odeslání v nabídce nejsou a zpráva jimi neprojde', function (string $channel) {
    $room = writeMyselfRoom($this);

    $refused = writeMyself($this, $room, ['text' => 'Nedojde.', 'channel' => $channel])->assertUnprocessable();

    expect($refused->json('code'))->toBe('unreachable_channel')
        ->and(writeMyselfOffer($this, $room))->toBe(['channels' => ['sms'], 'reply_channel' => 'sms'])
        ->and(Outbound::outgoing($room['company'], $room['room']))->toBe([]);
    ApiContract::matches($refused, 'POST', WRITE_PATH);
})->with(['share', 'email']);

it('hovor v nabídce není, ani když by pro něj odeslání bylo', function () {
    app()->bind('test.transport.phone', fn () => new TestTransport('phone'));
    app()->tag(['test.transport.phone'], RoomsServiceProvider::TRANSPORTS);
    $room = writeMyselfRoom($this, 'phone');

    expect(writeMyselfOffer($this, $room))->toBe(['channels' => ['sms'], 'reply_channel' => 'sms']);
});

it('zákaznice psala e-mailem, který odejít nejde: nic se nepředvybere a bez volby zpráva neprojde', function () {
    $room = writeMyselfRoom($this, 'email');

    $refused = writeMyself($this, $room, ['text' => 'Bez volby.'])->assertUnprocessable();
    $sms = writeMyself($this, $room, ['text' => 'Pošlu SMS.', 'channel' => 'sms'])->assertCreated();

    expect(writeMyselfOffer($this, $room))->toBe(['channels' => ['sms'], 'reply_channel' => null])
        ->and($refused->json('code'))->toBe('unreachable_channel')
        ->and($sms->json('channel'))->toBe('sms');
});

it('místnost se skrytým číslem SMS nemá: nabídka je prázdná a zpráva neprojde', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = ['token' => $token, 'company' => $company, 'room' => (string) Rooms::hiddenCall($company, 'hovor-1')->roomId];

    $default = writeMyself($this, $room, ['text' => 'Komu?'])->assertUnprocessable();
    $sms = writeMyself($this, $room, ['text' => 'Komu?', 'channel' => 'sms'])->assertUnprocessable();

    expect(writeMyselfOffer($this, $room))->toBe(['channels' => [], 'reply_channel' => null])
        ->and([$default->json('code'), $sms->json('code')])->toBe(['unreachable_channel', 'unreachable_channel'])
        ->and(Outbound::outgoing($company, $room['room']))->toBe([]);
});

it('na hovor jde bez volby SMS, kanál hovoru je odmítnutí', function () {
    $room = writeMyselfRoom($this, 'phone');

    $default = writeMyself($this, $room, ['text' => 'Volal jste, ozvu se.'])->assertCreated();
    $call = writeMyself($this, $room, ['text' => 'Zavolám.', 'channel' => 'phone'])->assertUnprocessable();

    expect($default->json('channel'))->toBe('sms')
        ->and($call->json('code'))->toBe('spoken_in_call');
    ApiContract::matches($call, 'POST', WRITE_PATH);
});

it('v režimu „mluvím jen já“ zpráva řemeslníka odejde', function () {
    $room = writeMyselfRoom($this);
    Outbound::silent($room['company'], $room['person']);

    $id = writeMyself($this, $room, ['text' => 'Píšu sám.'])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($room['company'], $id)->status)->toBe(OutboundStatus::Sent);
});

it('opakování se stejným klíčem zprávu nepošle znovu a vrátí tutéž', function () {
    $room = writeMyselfRoom($this);
    $key = (string) Str::uuid7();

    $first = writeMyself($this, $room, ['text' => 'Jen jednou.'], $key)->assertCreated()->json();
    $second = writeMyself($this, $room, ['text' => 'Jen jednou.'], $key)->assertCreated()->json();
    Outbound::dispatch('2026-11-03 10:02');

    expect($second)->toBe($first)
        ->and(Outbound::outgoing($room['company'], $room['room']))->toHaveCount(1)
        ->and(writeMyselfSms())->toHaveCount(1);
});

it('jiný klíč se stejným textem je nová zpráva', function () {
    $room = writeMyselfRoom($this);

    $first = writeMyself($this, $room, ['text' => 'Dorazím v 8.'])->assertCreated()->json('id');
    $second = writeMyself($this, $room, ['text' => 'Dorazím v 8.'])->assertCreated()->json('id');
    Outbound::dispatch('2026-11-03 10:02');

    expect($second)->not->toBe($first)
        ->and(writeMyselfSms())->toBe(['Dorazím v 8.', 'Dorazím v 8.']);
});

it('text na hranici délky projde, počítají se znaky, ne bajty', function () {
    $room = writeMyselfRoom($this);
    $text = str_repeat('č', 10000);

    expect(writeMyself($this, $room, ['text' => $text])->assertCreated()->json('body'))->toBe($text);
});

it('jinde než v „Píšu sám“ se mezery dál ořezávají', function () {
    Route::post('/api/test-trim', fn (Request $request) => ['text' => $request->input('text')]);
    $room = writeMyselfRoom($this);
    $url = "/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages";

    $this->postJson('/api/test-trim', ['text' => '  Ahoj  '])->assertExactJson(['text' => 'Ahoj']);
    expect(WriteRoomMessageRequest::verbatim(Request::create($url, 'POST')))->toBeTrue()
        ->and(WriteRoomMessageRequest::verbatim(Request::create($url, 'GET')))->toBeFalse()
        ->and(WriteRoomMessageRequest::verbatim(Request::create("/api/companies/{$room['company']->id}/x/rooms/{$room['room']}/messages", 'POST')))->toBeFalse()
        ->and(WriteRoomMessageRequest::verbatim(Request::create('/api/test-trim', 'POST')))->toBeFalse();
});

it('bez klíče, bez textu nebo s neznámým kanálem je chyba ověření', function (array $body, bool $keyed, ?string $code) {
    $room = writeMyselfRoom($this);
    $request = $this->withToken($room['token']);
    $url = "/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages";

    $response = ($keyed ? $request->postJson($url, $body, IdempotencyKey::header()) : $request->postJson($url, $body))->assertUnprocessable();
    expect($response->json('code'))->toBe($code)
        ->and(Outbound::outgoing($room['company'], $room['room']))->toBe([]);
})->with([
    'bez klíče' => [['text' => 'Ahoj.'], false, null],
    'bez textu' => [[], true, null],
    'jen mezery' => [['text' => "  \n "], true, null],
    'moc dlouhý' => [['text' => str_repeat('č', 10001)], true, null],
    'neznámý kanál' => [['text' => 'Ahoj.', 'channel' => 'fax'], true, 'unknown_channel'],
]);

it('firma A i její člen s ID místnosti firmy B dostanou 404 a nic neodejde', function () {
    $mine = writeMyselfRoom($this);
    $foreign = writeMyselfRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($mine['company'], $member, 'member');

    writeMyself($this, ['token' => $mine['token'], 'company' => $mine['company'], 'room' => $foreign['room']], ['text' => 'Cizí.'])->assertNotFound();
    writeMyself($this, $foreign, ['text' => 'Cizí firma.'], token: $mine['token'])->assertNotFound();
    writeMyself($this, $foreign, ['text' => 'Člen cizí firmy.'], token: $memberToken)->assertNotFound();

    expect(Outbound::outgoing($mine['company'], $mine['room']))->toBe([])
        ->and(Outbound::outgoing($foreign['company'], $foreign['room']))->toBe([]);
});

it('aktivní člen může napsat zákazníkovi přes Píšu sám', function () {
    $room = writeMyselfRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');

    writeMyself($this, $room, ['text' => 'Napíšu vám zítra.'], token: $memberToken)->assertCreated()
        ->assertJsonPath('body', 'Napíšu vám zítra.')
        ->assertJsonPath('author_kind', 'tradesman')
        ->assertJsonPath('status', 'queued');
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
    writeMyself($this, $room, ['text' => 'Píšu sám.'])->assertCreated();
    Outbound::dispatch('2026-11-03 10:02');

    $handoff = Outbound::queued($room['company'], Outbound::send($room['company'], $room['room'], new HandoffTemplate, InitiatedBy::Reply));
    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($room['company'], $handoff->id)->ai_disclosure)->toBeTrue();
});

it('místnost, kterou člověku založila karta, než napsal (#1921, #1926): nabídne SMS na zapsané číslo a zpráva bez volby odejde', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    // Kartu se zprávou za řemeslníka zakládá místnost touto akcí (PersonContact::room()).
    $opened = CompanyActions::run($company, new OpenPersonRoom(People::create($company, 'Jan Novák', '+420731000111')));
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $opened->data['room_id']];

    $offer = writeMyselfOffer($this, $room);
    $default = writeMyself($this, $room, ['text' => 'Dobrý den, ozývám se.'])->assertCreated();
    $sms = writeMyself($this, $room, ['text' => 'Ještě jednou.', 'channel' => 'sms'])->assertCreated();
    Outbound::dispatch('2026-11-03 10:02');
    $sent = Outbound::message($company, $default->json('id'));

    // Vybraný kanál bez „jen doručitelným“ (odpověď z karty) do místnosti bez vstupu nejde: první zprávu má jen výslovná volba.
    $unchecked = app(CustomerOutbox::class)->send(Actor::tradesman($company->id, Proposals::tradesman($company)), $room['room'], new TradesmanText('Bez kontroly.'), InitiatedBy::Tradesman, 'bez-kontroly', via: 'sms');

    expect($offer)->toBe(['channels' => ['sms'], 'reply_channel' => 'sms'])
        ->and($unchecked->rejectionCode(''))->toBe('no_reply_channel')
        ->and([$sent->channel, $sent->reply_to_id, $sent->status])->toBe(['sms', null, OutboundStatus::Sent])
        ->and($sms->json('channel'))->toBe('sms')
        // Člověk, který ještě nenapsal, pozná z první zprávy, kdo píše (#1591); účet vlastníka jméno nemá.
        ->and(writeMyselfSms())->toBe(["Dobrý den, ozývám se.\n\nřemeslník, ".$company->name, 'Ještě jednou.']);
});

it('místnost člověka bez zapsaného kontaktu, který nenapsal: nabídka je prázdná a zpráva neprojde', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $opened = CompanyActions::run($company, new OpenPersonRoom((string) People::run($company, new CreatePerson('Jan Novák', roles: [PersonRole::Customer]))->data['person_id']));
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $opened->data['room_id']];

    $default = writeMyself($this, $room, ['text' => 'Komu?'])->assertUnprocessable();

    expect(writeMyselfOffer($this, $room))->toBe(['channels' => [], 'reply_channel' => null])
        ->and($default->json('code'))->toBe('no_reply_channel')
        ->and(Outbound::outgoing($company, $room['room']))->toBe([]);
});

it('kontaktní osoba napsala SMS do místnosti zákazníka bez čísla: SMS jde jí, ne zákazníkovi místnosti', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $email = Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: 'novak@example.cz'));
    Rooms::sms($company, '+420731000111', 'Píšu za manžela.', roomPersonId: $email->senderPersonId);
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $email->roomId];

    $sms = writeMyself($this, $room, ['text' => 'Dobrý den, ozvu se.', 'channel' => 'sms'])->assertCreated();
    Outbound::dispatch('2026-11-03 10:02');

    expect($sms->json('channel'))->toBe('sms')
        ->and(writeMyselfSms())->toBe(['Dobrý den, ozvu se.']);
});
