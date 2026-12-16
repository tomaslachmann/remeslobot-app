<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zpráva na pokyn řemeslníka zákazníkovi bez jména přes šev tahu s falešným modelem (#1183, ze zkoušky
 * fáze 2): zákazník z SMS je známý jen číslem a místností. Příjemce určí strukturovaná identita
 * (člověk z adresy záznamu šuplíku, místnost), ne jméno; chybějící jméno není důvod se ptát a schválení
 * nese karta se zprávou.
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
    $this->scene = Appointments::scene();
    unnamedDrain();
});

const UNNAMED_TEXT = 'Slevu nedám, lišty vám ale udělám za 1 500 Kč.';

const UNNAMED_INSTRUCTION = 'Napiš tomu zákazníkovi z Korunní, že slevu nedám, ale lišty mu udělám za 1 500 Kč.';

function unnamedDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Zákazník bez jména, který firmě napsal SMS, s poptávkou na Korunní; vrátí jeho ID a místnost.
 *
 * @return array{person: string, room: string}
 */
function unnamedCustomer(Appointments $scene): array
{
    $received = Rooms::sms($scene->company, '+420731000333', 'Dobrý den, potřebuju vyměnit lišty v obýváku, Korunní 20, Praha 2.');
    $person = $received->senderPersonId ?? throw new LogicException('Zpráva nepřiřadila zákazníka.');
    Jobs::create($scene->company, $person, 'Výměna podlahových lišt v obýváku', 'Korunní 20, Praha 2');
    unnamedDrain();

    return ['person' => $person, 'room' => (string) $received->roomId];
}

/** Volání `draft_customer_message` bez jména; zpráva se opře o pokyn řemeslníka. */
function unnamedDraft(Appointments $scene, array $target): Closure
{
    return fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['text' => UNNAMED_TEXT, 'claims' => TradesmanTurns::saidClaims($scene), ...$target], id: 'call_draft');
}

/**
 * Tah řemeslníka s pokynem a jedním voláním nástroje; `$checked` = kontrola proti diktátu proběhne a projde. S `$dictatedFrom`
 * řemeslník diktuje z místnosti zákazníka: zpráva nese `room_id` jako z API (`RoomDictationTest`) a model ho má u zprávy.
 */
function unnamedTurn(Appointments $scene, array $target, bool $checked = true, ?string $dictatedFrom = null): FakeModel
{
    $model = TradesmanTurns::ask($scene, UNNAMED_INSTRUCTION, [unnamedDraft($scene, $target), ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Máš to na kartě ke schválení.')], $dictatedFrom);
    unnamedDrain();

    return $model;
}

/** @return list<array<string, mixed>> všechny karty firmy, ať je vidět i otázka navíc */
function unnamedCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->orderBy('created_at')->get()->map(fn (object $card) => (array) $card)->all());
}

/** Adresa záznamu druhu `$kind` z posledního výsledku nástroje, jak ji model viděl. */
function unnamedAddressIn(Prompt $prompt, string $kind): string
{
    $result = array_last($prompt->messages)->content[0]->content;

    return preg_match('#'.$kind.'/[0-9a-f-]{36}#', $result, $found) === 1 ? $found[0] : throw new LogicException("Ve výsledku není adresa {$kind}: {$result}");
}

it('„napiš tomu zákazníkovi z Korunní“: Bára ho najde přes zakázku ve šuplíku, karta se zprávou jde do jeho místnosti bez otázky na jméno a po schválení zpráva odejde', function () {
    $target = unnamedCustomer($this->scene);

    $model = TradesmanTurns::ask($this->scene, UNNAMED_INSTRUCTION, [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Korunní', 'kinds' => ['jobs']], text: 'Najdu si tu zakázku.', id: 'call_search'),
        fn (Prompt $prompt) => Reply::withToolCall(GetRecordTool::NAME, ['address' => unnamedAddressIn($prompt, 'jobs')], id: 'call_record'),
        fn (Prompt $prompt) => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['person_id' => unnamedAddressIn($prompt, 'people'), 'text' => UNNAMED_TEXT, 'claims' => TradesmanTurns::saidClaims($this->scene)], id: 'call_draft'),
        ReplyTurns::checkPasses(),
        Reply::withText('Máš to na kartě ke schválení.'),
    ]);
    unnamedDrain();
    $cards = unnamedCards($this->scene);

    expect($model->remaining())->toBe(0)
        ->and(array_column(RecordTools::results($model), 'error'))->toBe([false, false, false])
        ->and(array_last(RecordTools::results($model))['text'])->toBe(DraftCustomerMessageTool::READY)
        ->and(array_column($cards, 'type'))->toBe(['approval'])
        ->and($cards[0]['subject_type'])->toBe('room')
        ->and($cards[0]['subject_id'])->toBe($target['room'])
        ->and(json_decode($cards[0]['payload'], true)['text'])->toBe('Komu: +420 731 000 333. Napsala bych takhle. Můžu to poslat?')
        ->and(CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->count()))->toBe(0);

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $cards[0]['id'], ['decision' => 'approve']);
    unnamedDrain();
    $sent = CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->get()->all());

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($target['room'])
        ->and($sent[0]->body)->toBe(UNNAMED_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman);
});

it('místnost z rozhovoru určí příjemce bez jména a karta jde do ní', function () {
    $target = unnamedCustomer($this->scene);

    $model = unnamedTurn($this->scene, ['room_id' => $target['room']], dictatedFrom: $target['room']);
    $cards = unnamedCards($this->scene);

    expect(array_last(RecordTools::results($model))['text'])->toBe(DraftCustomerMessageTool::READY)
        ->and(array_column($cards, 'type'))->toBe(['approval'])
        ->and($cards[0]['subject_id'])->toBe($target['room']);
});

it('holé ID člověka bez jména karta bere stejně jako jeho adresu people/…', function () {
    $target = unnamedCustomer($this->scene);
    BlindFake::knows($target['person'], 'zákazník z přípravy testu; Bára ho má z hledání přes zakázku (první test), test hlídá jen holé ID');

    unnamedTurn($this->scene, ['person_id' => $target['person']]);

    expect(unnamedCards($this->scene)[0]['subject_id'])->toBe($target['room']);
});

it('popis místo jména nikoho neurčí: karta nevznikne a výsledek vede ke šuplíku, ne k otázce na jméno', function () {
    unnamedCustomer($this->scene);

    $model = unnamedTurn($this->scene, ['name' => 'Neznámý zákazník z Korunní 20'], checked: false);

    expect(RecordTools::results($model)[0]['text'])->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(unnamedCards($this->scene))->toBe([]);
});

it('izolace firem: místnost i adresa člověka z jiné firmy dopadnou jako neexistující a karta nevznikne nikde', function (string $field) {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $foreign = unnamedCustomer($other);
    $value = ['room_id' => $foreign['room'], 'person_id' => "people/{$foreign['person']}"][$field];
    BlindFake::knows($field === 'room_id' ? $foreign['room'] : $foreign['person'], 'schválně poslaná místnost nebo člověk jiné firmy: test hlídá, že je firma tahu nenajde');

    $model = unnamedTurn($this->scene, [$field => $value], checked: false);

    expect(RecordTools::results($model)[0]['text'])->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(unnamedCards($this->scene))->toBe([])
        ->and(unnamedCards($other))->toBe([]);
})->with(['room_id', 'person_id']);

it('adresa jiného druhu ani nesmysl v identitě nikoho neurčí', function (string $field, Closure $value) {
    $target = unnamedCustomer($this->scene);
    $given = $value($target, $this->scene);
    if (str_contains($given, '/')) {
        BlindFake::knows(explode('/', $given)[1], 'schválně adresa jiného druhu: test hlídá, že nikoho neurčí');
    }

    $model = unnamedTurn($this->scene, [$field => $given], checked: false);

    expect(RecordTools::results($model)[0]['text'])->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(unnamedCards($this->scene))->toBe([]);
})->with([
    'zakázka místo člověka' => ['person_id', fn (array $target, Appointments $scene) => "jobs/{$scene->jobId}"],
    'člověk jako zakázka' => ['person_id', fn (array $target) => "jobs/{$target['person']}"],
    'místnost, která není' => ['room_id', fn () => 'není-to-uuid'],
]);

it('místnost bez člověka (skryté číslo) nikoho neurčí: karta ani zpráva nevznikne', function () {
    unnamedCustomer($this->scene);
    $hidden = (string) Rooms::sms($this->scene->company, null, 'Ozvěte se mi.')->roomId;
    unnamedDrain();

    $model = unnamedTurn($this->scene, ['room_id' => $hidden], checked: false, dictatedFrom: $hidden);

    expect(RecordTools::results($model)[0]['text'])->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(unnamedCards($this->scene))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->count()))->toBe(0);
});

it('místnost bez člověka spolu se jménem nebo person_id: rozpor, ne „nikdo“, a karta nevznikne', function (Closure $named) {
    $target = unnamedCustomer($this->scene);
    $hidden = (string) Rooms::sms($this->scene->company, null, 'Ozvěte se mi.')->roomId;
    unnamedDrain();
    BlindFake::knows($target['person'], 'zákazník z přípravy testu: test ho posílá schválně spolu s místností bez člověka');

    $model = unnamedTurn($this->scene, ['room_id' => $hidden, ...$named($target)], checked: false, dictatedFrom: $hidden);
    $result = RecordTools::results($model)[0];

    expect($result['text'])->toBe(DraftCustomerMessageTool::CONFLICT)
        ->and($result['error'])->toBeTrue()
        ->and(unnamedCards($this->scene))->toBe([]);
})->with([
    'person_id' => [fn (array $target) => ['person_id' => $target['person']]],
    'číslo jako jméno' => [fn (array $target) => ['name' => '+420731000333']],
]);

it('místnost, která ve firmě není, spolu s person_id: rozpor, ne „nikdo“, a karta nevznikne', function () {
    $target = unnamedCustomer($this->scene);
    $missing = (string) Str::uuid7();
    BlindFake::knows($target['person'], 'zákazník z přípravy testu: test ho posílá schválně spolu s neexistující místností');
    BlindFake::knows($missing, 'neexistující místnost: test ověřuje, že rozpor selže zavřeně');

    $model = unnamedTurn($this->scene, ['room_id' => $missing, 'person_id' => $target['person']], checked: false);
    $result = RecordTools::results($model)[0];

    expect($result['text'])->toBe(DraftCustomerMessageTool::CONFLICT)
        ->and($result['error'])->toBeTrue()
        ->and(unnamedCards($this->scene))->toBe([]);
});

it('přesměrovaná místnost určí zákazníka cílové místnosti a karta jde do ní', function () {
    $target = unnamedCustomer($this->scene);
    $old = (string) Rooms::sms($this->scene->company, null, 'Tady ten z Korunní.')->roomId;
    unnamedDrain();
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $old)->update(['assigned_room_id' => $target['room']]);

    unnamedTurn($this->scene, ['room_id' => $old], dictatedFrom: $old);

    expect(array_column(unnamedCards($this->scene), 'subject_id'))->toBe([$target['room']]);
});

it('room_id a člověk podle person_id nebo jména na různé lidi: volání selže zavřeně a karta nevznikne nikde', function (Closure $other) {
    $target = unnamedCustomer($this->scene);
    $jana = People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    Rooms::sms($this->scene->company, '+420777555444', 'Kdy dorazíte?');
    unnamedDrain();
    BlindFake::knows($jana, 'jiný člověk z přípravy testu: test ho posílá schválně, aby ověřil rozpor s místností');

    $model = unnamedTurn($this->scene, ['room_id' => $target['room'], ...$other($jana)], checked: false, dictatedFrom: $target['room']);
    $result = RecordTools::results($model)[0];

    expect($result['text'])->toBe(DraftCustomerMessageTool::CONFLICT)
        ->and($result['error'])->toBeTrue()
        ->and(unnamedCards($this->scene))->toBe([]);
})->with([
    'celé jméno jiného' => [fn (string $jana) => ['name' => 'Jana Nováková']],
    'person_id jiného' => [fn (string $jana) => ['person_id' => $jana]],
    'část jména, která nikoho jistě neurčí' => [fn (string $jana) => ['name' => 'Nováková']],
]);

it('room_id spolu s číslem nebo adresou téhož člověka kartu založí', function (Closure $same) {
    $target = unnamedCustomer($this->scene);
    BlindFake::knows($target['person'], 'týž zákazník z přípravy testu: test ho posílá schválně spolu s místností diktátu, aby ověřil shodu');

    unnamedTurn($this->scene, ['room_id' => $target['room'], ...$same($target)], dictatedFrom: $target['room']);

    expect(array_column(unnamedCards($this->scene), 'subject_id'))->toBe([$target['room']]);
})->with([
    'číslo v name' => [fn (array $target) => ['name' => '+420731000333']],
    'adresa v person_id' => [fn (array $target) => ['person_id' => "people/{$target['person']}"]],
]);

it('schéma: jméno je volitelné a příjemce jde určit místností', function () {
    $schema = json_decode(app(TurnTools::class)->get(DraftCustomerMessageTool::NAME)->definition()->parametersSchema, true);

    expect($schema['required'])->toBe(['text', 'claims'])
        ->and($schema['properties'])->toHaveKeys(['name', 'person_id', 'room_id']);
});
