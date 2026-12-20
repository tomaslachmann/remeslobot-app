<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationRoom;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Diktát z místnosti zákazníka přes API (#1212, navazuje na #1183): aplikace pošle zprávu rozhovoru s `room_id`
 * a Bára připraví kartu zákazníkovi té místnosti, i když nemá jméno. Kontrola proti diktátu (#181) i schválení
 * karty platí stejně jako u zprávy bez místnosti. Šev je HTTP API a tah s falešným modelem. Místnost diktátu hlídá i zpráva,
 * kterou Bára píše sama (`write_customer`, návrh #2064 díl 2): jiná místnost ve volání nepošle nic a karta nevznikne. Jiného
 * zákazníka než místnosti diktátu jmenuje řemeslník jménem: rozpor `room_id` × jméno řekne, komu místnost patří, a výsledek
 * odeslání nese skutečného příjemce (živá zkouška #2142: S3).
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-18 16:00');
    Queue::fake();
    ['token' => $this->token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $company = Companies::find($company);
    $received = Rooms::sms($company, '+420731000333', 'Dobrý den, potřebuju vyměnit lišty v obýváku, Korunní 20, Praha 2.');
    $this->customer = (string) $received->senderPersonId;
    $this->room = (string) $received->roomId;
    $this->scene = new Appointments($company, $user->id, $this->customer, Jobs::create($company, $this->customer, 'Výměna podlahových lišt', 'Korunní 20, Praha 2'));
    roomDictationDrain();
});

const DICTATED = 'Napiš mu, že slevu nedám, ale lišty mu udělám za 1 500 Kč.';

const DICTATED_TEXT = 'Slevu nedám, lišty vám ale udělám za 1 500 Kč.';

function roomDictationDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Zpráva z aplikace: PUT do rozhovoru, s místností, nebo bez ní. */
function roomDictationPut(mixed $test, ?string $room, ?string $entry = null, string $text = DICTATED): TestResponse
{
    return $test->withToken($test->token)->putJson(
        "/api/companies/{$test->scene->company->id}/conversation/messages/".($entry ?? Str::uuid7()),
        ['text' => $text, ...($room === null ? [] : ['room_id' => $room])],
    );
}

/** Tah nad zprávou, kterou už API zapsalo: model zavolá nástroj s `room_id` a odpoví. */
function roomDictationTurn(mixed $test, array $target, bool $checked = true): FakeModel
{
    $model = FakeModel::swap([
        fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['text' => DICTATED_TEXT, 'claims' => TradesmanTurns::saidClaims($test->scene), ...$target], id: 'call_draft'),
        ...($checked ? [ReplyTurns::checkPasses()] : []),
        Reply::withText('Máš to na kartě ke schválení.'),
    ]);
    TradesmanTurns::run($test->scene);
    roomDictationDrain();

    return $model;
}

/** @return list<array<string, mixed>> */
function roomDictationCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => DB::table('proposals')->orderBy('created_at')->get()->map(fn (object $card) => (array) $card)->all());
}

it('diktát z místnosti: parťák dostane místnost u zprávy, karta jde zákazníkovi bez jména a po schválení odejde', function () {
    $put = roomDictationPut($this, $this->room)->assertOk();
    ApiContract::matches($put, 'PUT', '/companies/{company}/conversation/messages/{entry}');
    $model = roomDictationTurn($this, ['room_id' => $this->room]);
    $cards = roomDictationCards($this);

    expect($put->json('text'))->toBe(DICTATED)
        ->and(json_decode(Turns::inputsOf($model->prompts()[0]), true)[0]['room_id'])->toBe($this->room)
        ->and(array_last(RecordTools::results($model))['text'])->toBe(DraftCustomerMessageTool::READY)
        ->and(array_column($cards, 'type'))->toBe(['approval'])
        ->and($cards[0]['subject_id'])->toBe($this->room)
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === DictatedMessageCheck::NAME))->toHaveCount(1)
        ->and(CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->count()))->toBe(0);

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $cards[0]['id'], ['decision' => 'approve']);
    roomDictationDrain();
    $sent = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->get()->all());

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($this->room)
        ->and($sent[0]->body)->toBe(DICTATED_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman);
});

it('zpráva bez místnosti žádné room_id parťákovi nenese', function () {
    roomDictationPut($this, null)->assertOk();
    BlindFake::knows($this->customer, 'zákazník z přípravy testu; bez místnosti u zprávy ho Bára má z hledání, test hlídá, že zpráva room_id nenese');

    $model = roomDictationTurn($this, ['person_id' => $this->customer]);

    expect(Turns::inputsOf($model->prompts()[0]))->not->toContain('room_id')
        ->and(roomDictationCards($this)[0]['subject_id'])->toBe($this->room);
});

it('kontrola proti diktátu platí i z místnosti: co řemeslník neřekl, kartu nezaloží', function () {
    roomDictationPut($this, $this->room)->assertOk();
    $model = FakeModel::swap([
        fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['text' => 'Udělám to za 900 Kč.', 'claims' => TradesmanTurns::saidClaims($this->scene), 'room_id' => $this->room], id: 'call_draft'),
        ReplyTurns::checkFinds('900 Kč'),
        Reply::withText('Cenu 900 Kč jsi neřekl.'),
    ]);

    TradesmanTurns::run($this->scene);
    roomDictationDrain();

    expect(RecordTools::results($model)[0]['error'])->toBeTrue()
        ->and(roomDictationCards($this))->toBe([])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('místnost jiné firmy je 404 a do rozhovoru se nic nezapíše', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $foreign = (string) Rooms::sms($other->company, '+420731000444', 'Dobrý den')->roomId;
    roomDictationDrain();

    roomDictationPut($this, $foreign)->assertNotFound();

    expect(TradesmanTurns::entries($this->scene))->toBe([]);
});

it('neexistující místnost je 404, ID, které není UUID, 422', function () {
    roomDictationPut($this, (string) Str::uuid7())->assertNotFound();
    roomDictationPut($this, 'korunni')->assertStatus(422)->assertJsonValidationErrors('room_id');

    expect(TradesmanTurns::entries($this->scene))->toBe([]);
});

it('opakovaný požadavek se stejnou místností vrátí tentýž záznam, jiná místnost pod stejným ID je odmítnutí', function () {
    $entry = (string) Str::uuid7();
    $first = roomDictationPut($this, $this->room, $entry)->assertOk();

    roomDictationPut($this, $this->room, $entry)->assertOk()->assertJsonPath('seq', $first->json('seq'));
    roomDictationPut($this, null, $entry)->assertStatus(422)->assertJsonPath('code', 'entry_id_taken');

    expect(TradesmanTurns::entries($this->scene))->toHaveCount(1);
});

it('diktát z jedné místnosti, volání s jinou: karta nevznikne, nic neodejde a jinému člověku jde zpráva přes person_id', function () {
    $other = Rooms::sms($this->scene->company, '+420731000555', 'Dobrý den');
    roomDictationDrain();
    roomDictationPut($this, $this->room)->assertOk();
    BlindFake::knows((string) $other->roomId, 'schválně jiná místnost, než ze které řemeslník diktuje: test hlídá, že karta nevznikne');
    BlindFake::knows((string) $other->senderPersonId, 'jiný zákazník z přípravy testu; Bára ho má z hledání, test hlídá cestu přes person_id');

    $model = roomDictationTurn($this, ['room_id' => (string) $other->roomId], checked: false);

    expect(RecordTools::results($model)[0]['text'])->toBe(DictationRoom::MISMATCH)
        ->and(roomDictationCards($this))->toBe([])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);

    roomDictationPut($this, $this->room)->assertOk();
    roomDictationTurn($this, ['person_id' => (string) $other->senderPersonId]);

    expect(roomDictationCards($this)[0]['subject_id'])->toBe((string) $other->roomId);
});

it('model cituje jen starší zprávu bez místnosti, ale diktát tahu nese místnost: jiná místnost ve volání kartu nezaloží', function () {
    $other = Rooms::sms($this->scene->company, '+420731000555', 'Dobrý den');
    roomDictationDrain();
    roomDictationPut($this, null, text: 'Dnes jsem u nich byl.')->assertOk();
    $older = TradesmanTurns::lastSaid($this->scene);
    FakeModel::swap([Reply::withText('Rozumím.')]);
    TradesmanTurns::run($this->scene);
    roomDictationPut($this, $this->room)->assertOk();
    BlindFake::knows((string) $other->roomId, 'schválně jiná místnost, než ze které řemeslník diktuje: test hlídá, že karta nevznikne');

    $model = FakeModel::swap([
        fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['text' => DICTATED_TEXT, 'room_id' => (string) $other->roomId, 'claims' => [['kind' => 'tradesman_said', 'conversation_entry_id' => $older]]], id: 'call_draft'),
        Reply::withText('Nejde to.'),
    ]);
    TradesmanTurns::run($this->scene);

    expect(RecordTools::results($model)[0]['text'])->toBe(DictationRoom::MISMATCH)
        ->and(roomDictationCards($this))->toBe([])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('write_customer: diktát z jedné místnosti, volání s jinou: nic neodejde a karta nevznikne', function () {
    $other = Rooms::sms($this->scene->company, '+420731000555', 'Dobrý den');
    roomDictationDrain();
    roomDictationPut($this, $this->room, text: 'Napiš mu, ať pošle fotky lišt.')->assertOk();
    BlindFake::knows((string) $other->roomId, 'schválně jiná místnost, než ze které řemeslník píše: test hlídá, že nic neodejde');
    $model = FakeModel::swap([fn () => Reply::withToolCall(WriteCustomerTool::NAME, [
        'text' => 'Dobrý den, pošlete nám prosím fotky lišt.', 'topic' => 'messages', 'room_id' => (string) $other->roomId,
        TradesmanWriting::MESSAGE_IDS => [TradesmanTurns::lastSaid($this->scene)],
    ], id: 'call_write'), Reply::withText('Nejde to.')]);
    TradesmanTurns::run($this->scene);

    expect(RecordTools::results($model)[0]['text'])->toBe(TradesmanWriting::ELSEWHERE)
        ->and(roomDictationCards($this))->toBe([])
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0);
});

it('write_customer: diktát z místnosti, pokyn pro jiného zákazníka: rozpor řekne, komu místnost patří, a zpráva podle jména odejde jemu s příjemcem ve výsledku', function () {
    Rules::messagesDefault($this->scene->company);
    $zeman = People::create($this->scene->company, 'Petr Zeman', '+420731000666');
    $zemanRoom = (string) Rooms::sms($this->scene->company, '+420731000666', 'Dobrý den, posílám fotky koupelny.')->roomId;
    Outbound::send($this->scene->company, $zemanRoom, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-18 16:05');
    roomDictationDrain();
    roomDictationPut($this, $this->room, text: 'Ozvi se panu Zemanovi, ať pošle ještě fotky chodby.')->assertOk();
    BlindFake::knows($zeman, 'člověk z přípravy testu; test hlídá, že zpráva podle jména jde jemu, ne zákazníkovi místnosti');
    $write = fn (array $recipient, string $id) => fn () => Reply::withToolCall(WriteCustomerTool::NAME, [
        ...$recipient, 'text' => 'Pošlete prosím ještě fotky chodby.', 'topic' => 'messages',
        TradesmanWriting::MESSAGE_IDS => [TradesmanTurns::lastSaid($this->scene)],
    ], id: $id);
    $model = FakeModel::swap([
        $write(['name' => 'Petr Zeman', 'room_id' => $this->room], 'call_both'),
        $write(['name' => 'Petr Zeman'], 'call_name'), ReplyTurns::checkPasses(),
        Reply::withText('Panu Zemanovi jsem napsala.'),
    ]);
    TradesmanTurns::run($this->scene);
    $roomCustomer = CompanyContext::run($this->scene->company->id, fn () => Person::query()->findOrFail($this->customer)->shownName());

    expect(ReplyTurns::results($model))->toBe([
        [sprintf(TradesmanWriting::CONFLICT, $roomCustomer), true],
        [TradesmanWriting::SENT.CustomerCard::recipient('Petr Zeman'), false],
    ])
        ->and(Outbound::outgoing($this->scene->company, $this->room))->toBe([])
        ->and(array_filter(Outbound::outgoing($this->scene->company, $zemanRoom), fn (RoomMessage $message) => $message->template === null))->toHaveCount(1);
});
