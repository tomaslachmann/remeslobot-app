<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\SendWhen;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Opakování „Píšu sám“ se stejným klíčem (#771), tabulka schválená zakladatelem 9. 11. 2026:
 * stejný klíč dá vždy stejný výsledek. Opakování vrátí, co vzniklo poprvé, i když zákazník
 * mezitím napsal; jinak by řemeslník poslal zprávu podruhé, u SMS za peníze.
 */

const REPLAY_PATH = '/companies/{company}/rooms/{room}/messages';

const REPLAY_REUSED = 'idempotency_key_reused';

afterEach(fn () => Outbound::resetClock());

/**
 * Vlastník firmy a zákazník, který napsal kanálem `$channel`.
 *
 * @return array{token: string, user: mixed, company: Company, room: string, input: string, person: string}
 */
function replayRoom(TestCase $test, string $channel = 'sms'): array
{
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($test);
    $company = Companies::find($companyId);

    return ['token' => $token, 'user' => $user, 'company' => $company, ...Outbound::customer($company, $channel)];
}

/**
 * Řemeslník pošle text tak, jak ho posílá telefon.
 *
 * @param  array{token: string, company: Company, room: string}  $room
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function replayWrite(TestCase $test, array $room, array $body, string $key, ?string $token = null): TestResponse
{
    return $test->withToken($token ?? $room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages", $body, IdempotencyKey::header($key));
}

/** Odchozích zpráv v místnosti i událostí o jejich zařazení ve firmě je právě `$count`. */
function replayExpectSent(Company $company, string $room, int $count): void
{
    expect(Outbound::outgoing($company, $room))->toHaveCount($count)
        ->and(CompanyActions::events($company, 'room.message_queued'))->toHaveCount($count);
}

it('1: bez změny mezi požadavky vrátí tutéž zprávu', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Jen jednou.'], $key)->assertCreated()->json();
    $second = replayWrite($this, $room, ['text' => 'Jen jednou.'], $key)->assertCreated();

    ApiContract::matches($second, 'POST', REPLAY_PATH);
    expect($second->json())->toBe($first);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('2: zákazník napsal stejným kanálem, opakování vrátí tutéž zprávu', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'V sobotu v 8.'], $key)->assertCreated()->json();
    Outbound::write($room['company'], $room, 'sms');
    $second = replayWrite($this, $room, ['text' => 'V sobotu v 8.'], $key)->assertCreated();

    expect($second->json())->toBe($first);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('2: uložený text je přesně text z požadavku, ani o znak jinak', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();
    $text = "  Dobrý den,\n\nv sobotu  v 8.\tDejte vědět\u{00A0}🙂 Cafe\u{0301} \r\n ";

    $first = replayWrite($this, $room, ['text' => $text], $key)->assertCreated()->json();
    Outbound::write($room['company'], $room, 'sms');

    expect(replayWrite($this, $room, ['text' => $text], $key)->assertCreated()->json())->toBe($first);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('3: zákazník napsal jiným kanálem, opakování zůstane v původním kanálu', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Pošlu SMS.'], $key)->assertCreated()->json();
    Outbound::write($room['company'], $room, 'storefront');
    $second = replayWrite($this, $room, ['text' => 'Pošlu SMS.'], $key)->assertCreated();

    expect($second->json())->toBe($first)
        ->and($second->json('channel'))->toBe('sms');
    replayExpectSent($room['company'], $room['room'], 1);
});

it('4: zákazník napsal, opakování se stejným vybraným kanálem vrátí tutéž zprávu', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Vybral jsem SMS.', 'channel' => 'sms'], $key)->assertCreated()->json();
    Outbound::write($room['company'], $room, 'storefront');
    $second = replayWrite($this, $room, ['text' => 'Vybral jsem SMS.', 'channel' => 'sms'], $key)->assertCreated();

    expect($second->json())->toBe($first);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('5: po nové zprávě zákazníka je jiný text pod stejným klíčem konflikt a nic se nepošle', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    replayWrite($this, $room, ['text' => 'První verze.'], $key)->assertCreated();
    Outbound::write($room['company'], $room, 'sms');
    $second = replayWrite($this, $room, ['text' => 'Druhá verze.'], $key)->assertUnprocessable();

    ApiContract::matches($second, 'POST', REPLAY_PATH);
    expect($second->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('6: jiný vybraný kanál pod stejným klíčem je konflikt a nic se nepošle', function () {
    $room = replayRoom($this);
    Outbound::write($room['company'], $room, 'storefront');
    $key = (string) Str::uuid7();

    replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'storefront'], $key)->assertCreated();

    expect(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'sms'], $key)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('6: první pokus bez volby a opakování s jiným vybraným kanálem je konflikt', function () {
    $room = replayRoom($this);
    Outbound::write($room['company'], $room, 'storefront');
    $key = (string) Str::uuid7();

    expect(replayWrite($this, $room, ['text' => 'Text.'], $key)->assertCreated()->json('channel'))->toBe('storefront')
        ->and(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'sms'], $key)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('6: první pokus s volbou a opakování bez volby vrátí tutéž zprávu', function () {
    $room = replayRoom($this);
    Outbound::write($room['company'], $room, 'storefront');
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'sms'], $key)->assertCreated()->json();

    expect(replayWrite($this, $room, ['text' => 'Text.'], $key)->assertCreated()->json())->toBe($first);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('6: kanál hovoru není totéž co SMS, i když se na hovor odpovídá SMS', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'sms'], $key)->assertCreated();

    expect(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'phone'], $key)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('7: vrácená zpráva se znovu nezařadí, opakování ji vrátí ve stavu vrácená', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();
    $first = replayWrite($this, $room, ['text' => 'Ještě ne.'], $key)->assertCreated()->json();

    $this->withToken($room['token'])
        ->postJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages/{$first['id']}/undo", [], IdempotencyKey::header())
        ->assertOk();
    $second = replayWrite($this, $room, ['text' => 'Ještě ne.'], $key)->assertCreated();
    Outbound::dispatch('2026-11-03 10:02');

    expect($second->json('id'))->toBe($first['id'])
        ->and($second->json('status'))->toBe('undone')
        ->and(Outbound::message($room['company'], $first['id'])->status)->toBe(OutboundStatus::Undone)
        ->and(array_column(Outbound::sms(), 'phone'))->not->toContain('+420731000111');
    replayExpectSent($room['company'], $room['room'], 1);
});

it('8: místnost se přesměrovala, opakování na původní adrese vrátí tutéž zprávu', function (bool $assignFirst) {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $source = Rooms::receive($company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Dotaz.', conversationKey: 'chat-1'));
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $source->roomId];
    $assign = fn () => expect(CompanyActions::run($company, new AssignRoom((string) $source->roomId, (string) $own->senderPersonId))->ok())->toBeTrue();
    $key = (string) Str::uuid7();

    if ($assignFirst) {
        $assign();
    }
    $first = replayWrite($this, $room, ['text' => 'Dorazím v 8.'], $key)->assertCreated()->json();
    if (! $assignFirst) {
        $assign();
    }
    Rooms::sms($company, '+420731000111', 'A ještě něco.');
    $second = replayWrite($this, $room, ['text' => 'Dorazím v 8.'], $key)->assertCreated();

    expect($second->json('id'))->toBe($first['id'])
        ->and($second->json('channel'))->toBe($first['channel']);
    replayExpectSent($company, (string) $own->roomId, 1);
})->with(['přesměrování po prvním pokusu' => [false], 'přesměrování před prvním pokusem' => [true]]);

it('stejný klíč v jiné místnosti téže firmy je konflikt a nic se nepošle', function () {
    $room = replayRoom($this);
    $other = Outbound::customer($room['company'], 'sms', '+420731000222');
    $key = (string) Str::uuid7();

    replayWrite($this, $room, ['text' => 'Text.'], $key)->assertCreated();

    expect(replayWrite($this, ['token' => $room['token'], 'company' => $room['company'], 'room' => $other['room']], ['text' => 'Text.'], $key)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED)
        ->and(Outbound::outgoing($room['company'], $other['room']))->toBeEmpty();
    replayExpectSent($room['company'], $room['room'], 1);
});

it('9: odmítnutý pokus se opakováním nezmění, i když zákazník mezitím doplnil kontakt', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $person = CompanyActions::string(People::run($company, new CreatePerson('Jana', roles: [PersonRole::Customer], identifiers: []))->data['person_id'] ?? null, 'Člověk nevznikl.');
    $received = Rooms::receive($company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Dotaz.', senderPersonId: $person));
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $received->roomId];
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Pošlu SMS.', 'channel' => 'sms'], $key)->assertUnprocessable();
    expect(People::run($company, new AddPersonIdentifier($person, 'phone', '+420731000333'))->ok())->toBeTrue();
    $second = replayWrite($this, $room, ['text' => 'Pošlu SMS.', 'channel' => 'sms'], $key)->assertUnprocessable();

    ApiContract::matches($second, 'POST', REPLAY_PATH);
    expect($first->json('code'))->toBe('unreachable_channel')
        ->and($second->json())->toBe($first->json());
    replayExpectSent($company, $room['room'], 0);
});

it('9: odmítnutí bez vybraného kanálu platí i po přiřazení skrytého čísla ke kontaktu', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $hidden = Rooms::hiddenCall($company, 'hovor-1');
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $hidden->roomId];
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Komu?'], $key)->assertUnprocessable();
    expect(CompanyActions::run($company, new AssignRoom((string) $hidden->roomId, (string) $own->senderPersonId))->ok())->toBeTrue();
    $second = replayWrite($this, $room, ['text' => 'Komu?'], $key)->assertUnprocessable();

    expect($first->json('code'))->toBe('unreachable_channel')
        ->and($second->json())->toBe($first->json());
    replayExpectSent($company, (string) $own->roomId, 0);
});

it('9: nové ťuknutí s novým klíčem po doplnění kontaktu zprávu pošle', function () {
    Outbound::at('2026-11-03 10:00');
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $hidden = Rooms::hiddenCall($company, 'hovor-1');
    $room = ['token' => $token, 'company' => $company, 'room' => (string) $hidden->roomId];

    replayWrite($this, $room, ['text' => 'Komu?'], (string) Str::uuid7())->assertUnprocessable();
    expect(CompanyActions::run($company, new AssignRoom((string) $hidden->roomId, (string) $own->senderPersonId))->ok())->toBeTrue();

    expect(replayWrite($this, $room, ['text' => 'Teď už ano.'], (string) Str::uuid7())->assertCreated()->json('body'))->toBe('Teď už ano.');
    replayExpectSent($company, (string) $own->roomId, 1);
});

it('9: po odmítnutí vrátí jiný text pod stejným klíčem původní odmítnutí a nic se nepošle', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'První verze.', 'channel' => 'email'], $key)->assertUnprocessable();
    $second = replayWrite($this, $room, ['text' => 'Druhá verze.', 'channel' => 'email'], $key)->assertUnprocessable();

    expect($first->json('code'))->toBe('unreachable_channel')
        ->and($second->json())->toBe($first->json());
    replayExpectSent($room['company'], $room['room'], 0);
});

it('9: odmítnutí při zařazení se přehraje, zpráva se nezařazuje znovu', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();
    $port = new class implements OutboundMessages
    {
        public int $sends = 0;

        public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
        {
            $this->sends++;
            $forged = $this->sends === 1 ? (string) Str::uuid7() : $message->replyToId;

            return app(OutboundQueue::class)->send($actor, new OutboundMessage($message->companyId, $message->roomId, $message->channel, $forged, $message->content, $message->initiatedBy, $message->consent, $message->persona, $message->when), $idempotencyKey);
        }

        public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
        {
            return app(OutboundQueue::class)->stored($actor, $roomIds, $body, $channel, $idempotencyKey, $waitsForWindow);
        }
    };
    app()->instance(OutboundMessages::class, $port);

    $first = replayWrite($this, $room, ['text' => 'Text.'], $key)->assertUnprocessable();
    $second = replayWrite($this, $room, ['text' => 'Text.'], $key)->assertUnprocessable();

    expect($first->json('code'))->toBe('input_gone')
        ->and($second->json())->toBe($first->json())
        ->and($port->sends)->toBe(1);
    replayExpectSent($room['company'], $room['room'], 0);
});

it('9: odmítnutí hranice patří své místnosti, stejný klíč v jiné místnosti je konflikt', function () {
    $room = replayRoom($this);
    $other = ['token' => $room['token'], 'company' => $room['company'], ...Outbound::customer($room['company'], 'sms', '+420731000222')];
    $key = (string) Str::uuid7();

    expect(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'email'], $key)->assertUnprocessable()->json('code'))->toBe('unreachable_channel')
        ->and(replayWrite($this, $other, ['text' => 'Text.', 'channel' => 'email'], $key)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED)
        ->and(Outbound::outgoing($room['company'], $other['room']))->toBeEmpty();
    replayExpectSent($room['company'], $room['room'], 0);
});

it('10: požadavek jiného člena firmy se stejným klíčem je konflikt a nic se nepošle', function () {
    $room = replayRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');
    $key = (string) Str::uuid7();

    replayWrite($this, $room, ['text' => 'Text.'], $key)->assertCreated();

    expect(replayWrite($this, $room, ['text' => 'Text.'], $key, $memberToken)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
});

it('odmítnutí patří tomu, kdo ho dostal: jiný člen se stejným klíčem má konflikt', function () {
    $room = replayRoom($this);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');
    $key = (string) Str::uuid7();

    expect(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'email'], $key)->assertUnprocessable()->json('code'))->toBe('unreachable_channel')
        ->and(replayWrite($this, $room, ['text' => 'Text.', 'channel' => 'email'], $key, $memberToken)->assertUnprocessable()->json('code'))->toBe(REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 0);
});

it('11: stejný klíč v jiné firmě zprávu založí ve své firmě', function () {
    $room = replayRoom($this);
    $second = Companies::create('Novák instalace');
    Companies::addMember($second, $room['user'], 'owner');
    $foreign = ['token' => $room['token'], 'company' => $second, ...Outbound::customer($second, 'sms', '+420731000222')];
    $key = (string) Str::uuid7();

    $first = replayWrite($this, $room, ['text' => 'Text.'], $key)->assertCreated()->json();
    $other = replayWrite($this, $foreign, ['text' => 'Text.'], $key)->assertCreated()->json();

    expect($other['id'])->not->toBe($first['id']);
    replayExpectSent($room['company'], $room['room'], 1);
    replayExpectSent($second, $foreign['room'], 1);
});

it('souběh: první pokus doběhl během druhého a zákazník napsal, druhý vrátí tutéž zprávu, jen se stejnou volbou ráno', function (bool $firstMorning, bool $secondMorning, int $status) {
    $room = replayRoom($this);
    Outbound::write($room['company'], $room, 'sms');
    $input = $room['input'];
    app()->instance(OutboundMessages::class, new readonly class($input, $firstMorning) implements OutboundMessages
    {
        public function __construct(private string $earlierInput, private bool $firstMorning) {}

        public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
        {
            $queue = app(OutboundQueue::class);
            $queue->send($actor, new OutboundMessage($message->companyId, $message->roomId, $message->channel, $this->earlierInput, $message->content, $message->initiatedBy, $message->consent, $message->persona, $this->firstMorning ? SendWhen::WindowOpens : SendWhen::ByRules), $idempotencyKey);

            return $queue->send($actor, $message, $idempotencyKey);
        }

        public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
        {
            return app(OutboundQueue::class)->stored($actor, $roomIds, $body, $channel, $idempotencyKey, $waitsForWindow);
        }
    });

    $response = replayWrite($this, $room, ['text' => 'Text.', 'morning' => $secondMorning], (string) Str::uuid7())->assertStatus($status);

    expect($status === 201 ? $response->json('body') : $response->json('code'))->toBe($status === 201 ? 'Text.' : REPLAY_REUSED);
    replayExpectSent($room['company'], $room['room'], 1);
})->with([
    'Poslat a Poslat' => [false, false, 201],
    'ráno a ráno' => [true, true, 201],
    'Poslat a ráno je konflikt' => [false, true, 422],
    'ráno a Poslat je konflikt' => [true, false, 422],
]);

it('text se znakem NUL je odmítnutí i v opakování a nic se nepošle', function () {
    $room = replayRoom($this);
    $key = (string) Str::uuid7();

    expect(replayWrite($this, $room, ['text' => "Text\0."], $key)->assertUnprocessable()->json('code'))->toBe('invalid_input')
        ->and(replayWrite($this, $room, ['text' => "Text\0."], $key)->assertUnprocessable()->json('code'))->toBe('invalid_input');
    replayExpectSent($room['company'], $room['room'], 0);
});
