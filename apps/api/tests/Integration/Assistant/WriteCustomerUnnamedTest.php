<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Recipient\CustomerRecipient;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zpráva na pokyn řemeslníka zákazníkovi bez jména přes `write_customer` a šev tahu s falešným modelem (#1183, ze zkoušky
 * fáze 2; přeneseno z testů smazaného `draft_customer_message`, #2064 D1): zákazník z SMS je známý jen číslem a místností.
 * Příjemce určí strukturovaná identita (člověk z adresy záznamu šuplíku, místnost), ne jméno ({@see CustomerRecipient});
 * chybějící jméno není důvod se ptát. Dohoda o zprávách „zeptej se“, takže zpráva čeká na kartě a ta ukáže číslo.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zakázka ve šuplíku → `person_id` adresou `people/…`, holé id, místnost diktátu, přesměrovaná místnost | karta do místnosti zákazníka, „Komu: +420 731 000 333.“ |
 * | popis místo jména, cizí firma, adresa jiného druhu, nesmysl, místnost bez člověka (skryté číslo) | nikdo (`NOBODY` / `ROOM_NOBODY`), nic nevznikne |
 * | místnost bez člověka nebo neexistující spolu s `person_id` či číslem; `room_id` s jiným člověkem | rozpor (`CONFLICT`), nic nevznikne |
 * | `room_id` s číslem nebo adresou téhož člověka | karta |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-18 16:00');
    $this->scene = Appointments::scene();
    WriteCustomerScene::asks($this->scene);
    WriteCustomerScene::drain();
});

const WCU_TEXT = 'Pan Hájek slevu nedá, lišty vám ale udělá za 1 500 Kč.';

const WCU_INSTRUCTION = 'Napiš tomu zákazníkovi z Korunní, že slevu nedám, ale lišty mu udělám za 1 500 Kč.';

/**
 * Zákazník bez jména, který firmě napsal SMS, s poptávkou na Korunní a představením za sebou; vrátí jeho ID a místnost.
 *
 * @return array{person: string, room: string}
 */
function wcuCustomer(Appointments $scene): array
{
    $received = Rooms::sms($scene->company, '+420731000333', 'Dobrý den, potřebuju vyměnit lišty v obýváku, Korunní 20, Praha 2.');
    $person = $received->senderPersonId ?? throw new LogicException('Zpráva nepřiřadila zákazníka.');
    Jobs::create($scene->company, $person, 'Výměna podlahových lišt v obýváku', 'Korunní 20, Praha 2');
    WriteCustomerScene::greeted($scene, (string) $received->roomId);
    WriteCustomerScene::drain();

    return ['person' => $person, 'room' => (string) $received->roomId];
}

/**
 * Tah řemeslníka s pokynem a jedním voláním `write_customer` s příjemcem `$target`; `$checked` = kontrola proběhne a projde.
 * S `$dictatedFrom` řemeslník píše z místnosti zákazníka: zpráva nese `room_id` jako z API (`RoomDictationTest`).
 *
 * @param  array<string, mixed>  $target
 */
function wcuTurn(Appointments $scene, array $target, bool $checked = true, ?string $dictatedFrom = null): FakeModel
{
    $model = TradesmanTurns::ask($scene, WCU_INSTRUCTION, [WriteCustomerScene::write($scene, ['text' => WCU_TEXT, ...$target]), ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Mám to nachystané.')], $dictatedFrom);
    WriteCustomerScene::drain();

    return $model;
}

/** Adresa záznamu druhu `$kind` z posledního výsledku nástroje, jak ji model viděl. */
function wcuAddressIn(Prompt $prompt, string $kind): string
{
    $result = ReplyTurns::lastResult($prompt);

    return preg_match('#'.$kind.'/[0-9a-f-]{36}#', $result, $found) === 1 ? $found[0] : throw new LogicException("Ve výsledku není adresa {$kind}: {$result}");
}

/** Místnost bez člověka (skryté číslo). */
function wcuHidden(Appointments $scene, string $said = 'Ozvěte se mi.'): string
{
    $room = (string) Rooms::sms($scene->company, null, $said)->roomId;
    WriteCustomerScene::drain();

    return $room;
}

it('„napiš tomu zákazníkovi z Korunní“: Bára ho najde přes zakázku ve šuplíku, karta jde do jeho místnosti s jeho číslem a po schválení zpráva odejde', function () {
    $target = wcuCustomer($this->scene);

    $model = TradesmanTurns::ask($this->scene, WCU_INSTRUCTION, [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Korunní', 'kinds' => ['jobs']], text: 'Najdu si tu zakázku.', id: 'call_search'),
        fn (Prompt $prompt) => Reply::withToolCall(GetRecordTool::NAME, ['address' => wcuAddressIn($prompt, 'jobs')], id: 'call_record'),
        fn (Prompt $prompt) => WriteCustomerScene::write($this->scene, ['person_id' => wcuAddressIn($prompt, 'people'), 'text' => WCU_TEXT])(),
        ReplyTurns::checkPasses(),
        Reply::withText('Mám to nachystané.'),
    ]);
    WriteCustomerScene::drain();
    $results = ReplyTurns::results($model);
    $cards = WriteCustomerScene::cards($this->scene);

    expect($model->remaining())->toBe(0)
        ->and(array_column($results, 1))->toBe([false, false, false])
        ->and($results[2][0])->toStartWith(CustomerCard::PENDING)
        ->and(array_column($cards, 'type'))->toBe(['approval'])
        ->and($cards[0]['subject_type'])->toBe('room')
        ->and($cards[0]['subject_id'])->toBe($target['room'])
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe('Komu: +420 731 000 333. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $cards[0]['id'], ['decision' => 'approve']);
    WriteCustomerScene::drain();
    $sent = WriteCustomerScene::sent($this->scene);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($target['room'])
        ->and($sent[0]->body)->toContain(WCU_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman);
});

it('místnost z rozhovoru, holé ID i adresa people/… určí příjemce bez jména a karta jde do jeho místnosti', function (Closure $target, bool $fromRoom) {
    $customer = wcuCustomer($this->scene);
    BlindFake::knows($customer['person'], 'zákazník z přípravy testu; Bára ho má z hledání přes zakázku (první test), test hlídá jen identitu');

    wcuTurn($this->scene, $target($customer), dictatedFrom: $fromRoom ? $customer['room'] : null);

    expect(array_column(WriteCustomerScene::cards($this->scene), 'subject_id'))->toBe([$customer['room']]);
})->with([
    'místnost diktátu' => [fn (array $customer) => ['room_id' => $customer['room']], true],
    'holé ID' => [fn (array $customer) => ['person_id' => $customer['person']], false],
    'adresa people/…' => [fn (array $customer) => ['person_id' => "people/{$customer['person']}"], false],
]);

it('popis místo jména nikoho neurčí: nic nevznikne a výsledek vede k řemeslníkovi, ne k otázce na jméno', function () {
    wcuCustomer($this->scene);

    $model = wcuTurn($this->scene, ['name' => 'Neznámý zákazník z Korunní 20'], checked: false);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(PersonTargets::NOBODY)
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
});

it('izolace firem: místnost i adresa člověka z jiné firmy dopadnou jako neexistující a nic nevznikne nikde', function (string $field, string $result) {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $foreign = wcuCustomer($other);
    $value = ['room_id' => $foreign['room'], 'person_id' => "people/{$foreign['person']}"][$field];
    BlindFake::knows($field === 'room_id' ? $foreign['room'] : $foreign['person'], 'schválně poslaná místnost nebo člověk jiné firmy: test hlídá, že je firma tahu nenajde');

    $model = wcuTurn($this->scene, [$field => $value], checked: false);

    expect(ReplyTurns::results($model)[0][0])->toStartWith($result)
        ->and(WriteCustomerScene::cards($this->scene))->toBe([])
        ->and(WriteCustomerScene::cards($other))->toBe([]);
})->with([
    'room_id' => ['room_id', TradesmanWriting::ROOM_NOBODY],
    'person_id' => ['person_id', PersonTargets::NOBODY],
]);

it('adresa jiného druhu ani nesmysl v identitě nikoho neurčí', function (string $field, Closure $value, string $result) {
    $target = wcuCustomer($this->scene);
    $given = $value($target, $this->scene);
    if (str_contains($given, '/')) {
        BlindFake::knows(explode('/', $given)[1], 'schválně adresa jiného druhu: test hlídá, že nikoho neurčí');
    }

    $model = wcuTurn($this->scene, [$field => $given], checked: false);

    expect(ReplyTurns::results($model)[0][0])->toStartWith($result)
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->with([
    'zakázka místo člověka' => ['person_id', fn (array $target, Appointments $scene) => "jobs/{$scene->jobId}", PersonTargets::NOBODY],
    'člověk jako zakázka' => ['person_id', fn (array $target) => "jobs/{$target['person']}", PersonTargets::NOBODY],
    'místnost, která není' => ['room_id', fn () => 'není-to-uuid', TradesmanWriting::ROOM_NOBODY],
]);

it('místnost bez člověka (skryté číslo) nikoho neurčí: karta ani zpráva nevznikne', function () {
    wcuCustomer($this->scene);
    $hidden = wcuHidden($this->scene);

    $model = wcuTurn($this->scene, ['room_id' => $hidden], checked: false, dictatedFrom: $hidden);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(TradesmanWriting::ROOM_NOBODY)
        ->and(WriteCustomerScene::cards($this->scene))->toBe([])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
});

it('místnost bez člověka nebo mimo firmu spolu se jménem či person_id: rozpor, ne „nikdo“, a nic nevznikne', function (Closure $named, bool $hidden) {
    $target = wcuCustomer($this->scene);
    $room = $hidden ? wcuHidden($this->scene) : (string) Str::uuid7();
    BlindFake::knows($target['person'], 'zákazník z přípravy testu: test ho posílá schválně spolu s místností bez člověka');
    BlindFake::knows($room, 'místnost bez člověka nebo neexistující: test ověřuje, že rozpor selže zavřeně');

    $model = wcuTurn($this->scene, ['room_id' => $room, ...$named($target)], checked: false, dictatedFrom: $hidden ? $room : null);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($result)->toStartWith(sprintf(TradesmanWriting::CONFLICT, CustomerRecipient::NOBODY))
        ->and($error)->toBeTrue()
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->with([
    'skryté číslo s person_id' => [fn (array $target) => ['person_id' => $target['person']], true],
    'skryté číslo s číslem jako jménem' => [fn (array $target) => ['name' => '+420731000333'], true],
    'místnost mimo firmu s person_id' => [fn (array $target) => ['person_id' => $target['person']], false],
]);

it('přesměrovaná místnost určí zákazníka cílové místnosti a karta jde do ní', function () {
    $target = wcuCustomer($this->scene);
    $old = wcuHidden($this->scene, 'Tady ten z Korunní.');
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $old)->update(['assigned_room_id' => $target['room']]);

    wcuTurn($this->scene, ['room_id' => $old], dictatedFrom: $old);

    expect(array_column(WriteCustomerScene::cards($this->scene), 'subject_id'))->toBe([$target['room']]);
});

it('room_id a člověk podle person_id nebo jména na různé lidi: volání selže zavřeně a nic nevznikne', function (Closure $other) {
    $target = wcuCustomer($this->scene);
    $jana = People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    Rooms::sms($this->scene->company, '+420777555444', 'Kdy dorazíte?');
    WriteCustomerScene::drain();
    BlindFake::knows($jana, 'jiný člověk z přípravy testu: test ho posílá schválně, aby ověřil rozpor s místností');

    $model = wcuTurn($this->scene, ['room_id' => $target['room'], ...$other($jana)], checked: false, dictatedFrom: $target['room']);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($result)->toStartWith(sprintf(TradesmanWriting::CONFLICT, '+420 731 000 333'))
        ->and($error)->toBeTrue()
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->with([
    'celé jméno jiného' => [fn (string $jana) => ['name' => 'Jana Nováková']],
    'person_id jiného' => [fn (string $jana) => ['person_id' => $jana]],
    'část jména, která nikoho jistě neurčí' => [fn (string $jana) => ['name' => 'Nováková']],
]);

it('room_id spolu s číslem nebo adresou téhož člověka kartu založí', function (Closure $same) {
    $target = wcuCustomer($this->scene);
    BlindFake::knows($target['person'], 'týž zákazník z přípravy testu: test ho posílá schválně spolu s místností diktátu, aby ověřil shodu');

    wcuTurn($this->scene, ['room_id' => $target['room'], ...$same($target)], dictatedFrom: $target['room']);

    expect(array_column(WriteCustomerScene::cards($this->scene), 'subject_id'))->toBe([$target['room']]);
})->with([
    'číslo v name' => [fn (array $target) => ['name' => '+420731000333']],
    'adresa v person_id' => [fn (array $target) => ['person_id' => "people/{$target['person']}"]],
]);
