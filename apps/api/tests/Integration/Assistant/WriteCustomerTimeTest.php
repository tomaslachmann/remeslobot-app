<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WriteCustomer\Times\MessageTimes;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Čas ve vlastní zprávě zákazníkovi z rozhovoru s řemeslníkem jako údaj ({@see MessageTimes}, #2064; zakladatel 20. 12. 2026
 * na otázku po čase jako údaji, který vypisuje kód: „jo“). Model pošle `times` a v textu má místo `{time:n}`, frázi složí
 * kód. „Teď“ je pondělí 9. 11. 2026, zákaznice je po představení.
 *
 * | Volání | Výsledek |
 * |---|---|
 * | den a hodina, jen den, dva časy | zákaznice dostane fráze od kódu; kontrola dostane text s místy a časy zvlášť s původem `his_words` |
 * | bez času, den slovy; lhůta nebo rozsah slovy, i vedle místa (review #2440 S1) | slova odejdou beze změny, kontrola je dostane jako slova Báry |
 * | nález kontroly u času | čeká na jeho ano, karta i výsledek ukazují vypsaný čas, ne místo |
 * | datum nebo hodina mimo tvar, místo bez času, čas bez místa, den vedle místa, jiné místo | formální chyba, kontrola neběží, nic neodejde a druhé volání odejde |
 * | píše Hlídač | `times` nečte, text s místem neodejde |
 */

uses(CleanDatabase::class);

const WCM_TUESDAY = ['date' => '2026-11-10', 'time' => '08:00'];

const WCM_PHRASE = 'v úterý 10. listopadu v 8:00';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    $this->room = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444')['room'];
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Volání `write_customer` Novákové. @param list<mixed>|null $times */
function wcmWrite(Appointments $scene, string $text, mixed $times, string $id = 'call_write'): Closure
{
    return WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => $text, 'topic' => 'appointments', 'times' => $times], $id);
}

/** Podklady kontrolních volání zprávy v tahu. @return list<array<string, mixed>> */
function wcmChecks(FakeModel $model): array
{
    return array_map(ReplyTurns::checkInput(...), ReplyTurns::checkCalls($model, InitiatedMessageCheck::NAME));
}

/** @return list<string|null> texty, které zákaznici odešly */
function wcmBodies(Appointments $scene): array
{
    return array_map(fn (RoomMessage $message): ?string => $message->body, WriteCustomerScene::sent($scene));
}

it('čas z times vypíše kód a kontrola ho dostane zvlášť od slov Báry', function (string $text, ?array $times, string $body, ?array $evidence) {
    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, že přijdu zítra v osm.', [wcmWrite($this->scene, $text, $times), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);
    [$check] = wcmChecks($model);

    expect(ReplyTurns::results($model)[0])->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and(wcmBodies($this->scene))->toBe([$body])
        ->and($check['reply'])->toBe($text)
        ->and($check['times'] ?? null)->toBe($evidence);
})->with([
    'den a hodina' => ['Pan Hájek přijde {time:1}.', [WCM_TUESDAY], 'Pan Hájek přijde '.WCM_PHRASE.'.', [['place' => '{time:1}', 'phrase' => WCM_PHRASE, 'origin' => 'his_words']]],
    'jen den' => ['Pan Hájek přijde {time:1}.', [['date' => '2026-11-10', 'time' => null]], 'Pan Hájek přijde v úterý 10. listopadu.', [['place' => '{time:1}', 'phrase' => 'v úterý 10. listopadu', 'origin' => 'his_words']]],
    'dva časy' => [
        'Pan Hájek přijde {time:1} a hotovo bude {time:2}.', [WCM_TUESDAY, ['date' => '2026-11-13', 'time' => null]],
        'Pan Hájek přijde '.WCM_PHRASE.' a hotovo bude v pátek 13. listopadu.',
        [['place' => '{time:1}', 'phrase' => WCM_PHRASE, 'origin' => 'his_words'], ['place' => '{time:2}', 'phrase' => 'v pátek 13. listopadu', 'origin' => 'his_words']],
    ],
    'lhůta slovy' => ['Koupelna bude hotová do pátku.', null, 'Koupelna bude hotová do pátku.', null],
    'rozsah a přibližný čas slovy' => ['Pan Hájek přijde v úterý mezi osmou a desátou, ozve se kolem sedmé.', [], 'Pan Hájek přijde v úterý mezi osmou a desátou, ozve se kolem sedmé.', null],
    'čas na místě a lhůta slovy' => [
        'Pan Hájek přijde {time:1} a hotovo bude do pátku.', [WCM_TUESDAY],
        'Pan Hájek přijde '.WCM_PHRASE.' a hotovo bude do pátku.', [['place' => '{time:1}', 'phrase' => WCM_PHRASE, 'origin' => 'his_words']],
    ],
    'bez času, den slovy' => ['Hodí se vám ten čtvrtek, jak píšete?', null, 'Hodí se vám ten čtvrtek, jak píšete?', null],
]);

it('nález kontroly u času: karta i výsledek ukážou vypsaný čas, místo řemeslník ani Bára neuvidí', function () {
    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, že přijdu zítra.', [
        wcmWrite($this->scene, 'Pan Hájek přijde {time:1}.', [WCM_TUESDAY]), ReplyTurns::checkFinds('přijde {time:1}'), Reply::withText('V kolik přijdeš?'),
    ]);
    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card): bool => $card['type'] === 'approval'));

    expect(wcmBodies($this->scene))->toBe([])
        ->and(WriteCustomerScene::cardText($card))->toContain('jen si nejsem jistá tímhle: „přijde '.WCM_PHRASE.'“')
        ->and(data_get(json_decode((string) $card['payload'], true, flags: JSON_THROW_ON_ERROR), 'command.input.reply.text'))->toBe('Pan Hájek přijde '.WCM_PHRASE.'.')
        ->and(ReplyTurns::results($model)[0][0])->toContain('„přijde '.WCM_PHRASE.'“')->not->toContain('{time');
});

it('porušený tvar času nebo místa: kontrola neběží, nic neodejde a druhé volání odejde', function (string $text, mixed $times, string $says) {
    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, že přijdu zítra v osm.', [
        wcmWrite($this->scene, $text, $times), wcmWrite($this->scene, 'Pan Hájek přijde {time:1}.', [WCM_TUESDAY], 'call_again'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and($result)->toContain($says)
        // Kontrola běžela jen nad druhým voláním a zákaznice dostala jen jeho zprávu.
        ->and(wcmChecks($model))->toHaveCount(1)
        ->and(wcmBodies($this->scene))->toBe(['Pan Hájek přijde '.WCM_PHRASE.'.']);
})->with([
    'datum mimo tvar' => ['Přijde {time:1}.', [['date' => '10. 11.', 'time' => '08:00']], MessageTimes::INVALID],
    'neexistující den' => ['Přijde {time:1}.', [['date' => '2026-11-31', 'time' => null]], MessageTimes::INVALID],
    'hodina mimo tvar' => ['Přijde {time:1}.', [['date' => '2026-11-10', 'time' => 'v osm']], MessageTimes::INVALID],
    'místo bez času' => ['Přijde {time:1}.', null, 'místo {time:1} nemá v times svůj čas'],
    'čas bez místa' => ['Přijde zítra.', [WCM_TUESDAY], 'čas číslo 1 z times v textu není'],
    'den i vedle místa' => ['V úterý přijde {time:1}.', [WCM_TUESDAY], 'den ani hodinu vedle {time:1} do textu nepiš'],
    'místo mimo tvar' => ['Přijde {time:n}.', [WCM_TUESDAY], 'místo času má v textu tvar {time:n}'],
    'místo jiného nástroje' => ['Přijde {time:1}, zaplatíte {total:1}.', [WCM_TUESDAY], sprintf(OutgoingText::UNFILLED, WriteCustomerTool::UNSENT, '{total:1}')],
]);

it('Hlídač times nečte: text s místem neodejde a dostane, které místo v něm zůstalo', function () {
    CompanyActions::run($this->scene->company, new RecordCue('room', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Pan Hájek přijde {time:1}.', 'topic' => 'messages', 'times' => [WCM_TUESDAY]], id: 'call_watcher'), ReplyTurns::silent(),
    ]);
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now());
    Turns::run($this->scene->company, $this->room, AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(OutgoingText::UNFILLED, WriteCustomerTool::UNSENT, '{time:1}'), true])
        ->and(wcmChecks($model))->toBe([])
        ->and(wcmBodies($this->scene))->toBe([]);
});
