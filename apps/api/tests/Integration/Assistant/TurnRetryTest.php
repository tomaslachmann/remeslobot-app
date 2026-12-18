<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\ReturnedAnswer;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFailed;
use Tests\Support\Assistant\LookupTool;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Konec tahu vrácený režimem (#923): `TurnMode::finish()` vrátí odpověď s výtkou, Bára ji dostane
 * jako další zprávu tahu a odpoví znovu. Kolikrát už režim vracel, počítá jádro z kroků tahu.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** @return list<int> kolik odpovědí měl režim za sebou vrácených u každého konce */
function returnedAtEnds(): array
{
    return array_map(fn (TurnEnd $end) => $end->returned, TradesmanTestMode::$ended);
}

it('vrácená odpověď jde Báře s výtkou jako další zpráva tahu a nová odpověď skončí zase u režimu', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$rebukes = ['Tohle neprošlo, napiš to znovu.'];
    $first = Reply::withText('Máš tam 9 000 Kč.');
    $model = FakeModel::swap([$first, Reply::withText('Částku ti teď neřeknu.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);
    $retried = $model->prompts()[1]->messages;

    expect($model->remaining())->toBe(0)
        ->and(array_slice($retried, 1))->toEqual([Message::assistant($first), Message::user('Tohle neprošlo, napiš to znovu. '.ReturnedAnswer::KEEP)])
        ->and(array_map(fn (TurnEnd $end) => $end->reply->text(), TradesmanTestMode::$ended))->toBe(['Máš tam 9 000 Kč.', 'Částku ti teď neřeknu.'])
        ->and(returnedAtEnds())->toBe([0, 1])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply'])
        ->and($turn->state)->toBe('done')
        ->and(TradesmanTestMode::$fellBack)->toBe([]);
});

it('po výtce smí Bára znovu volat nástroje; odpověď s voláním se mezi vrácené nepočítá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$rebukes = ['Ověř si to.'];
    FakeModel::swap([
        Reply::withText('Je to v pořádku.'),
        new Reply([new ToolCall('call_1', 'lookup', '{}')], StopReason::ToolCall),
        Reply::withText('Ověřeno, je to v pořádku.'),
    ]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect(LookupTool::$runs)->toHaveCount(1)
        ->and(returnedAtEnds())->toBe([0, 1])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply', 'gate_decision:execute', 'tool_result', 'model_reply'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('obnovený tah počítá vrácené odpovědi z kroků, ne od nuly, a model znovu nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$rebukes = ['Tohle neprošlo, napiš to znovu.'];
    FakeModel::swap([Reply::withText('Máš tam 9 000 Kč.'), Reply::withText('Částku ti teď neřeknu.')]);
    Turns::breakTurnEnd();

    expect(fn () => Turns::run($a, $room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);

    Turns::repairInserts();
    $model = FakeModel::swap([]);
    Turns::run($a, $room, AssistantMode::Tradesman);

    expect(returnedAtEnds())->toBe([0, 1, 1])
        ->and($model->prompts())->toBe([])
        ->and(Turns::steps($a))->toBe(['model_reply', 'model_reply'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('režim, který vrací odpověď pořád, zastaví strop jádra: další pokusy jen do stropu, pak záloha a model už se nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$rebukes = array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 3, 'Pořád ne.');
    $model = FakeModel::swap(array_map(fn (int $i) => Reply::withText("Pokus {$i}."), range(1, TurnLoop::MAX_RETURNED_ANSWERS + 3)));

    Turns::run($a, $room, AssistantMode::Tradesman);
    [$turn] = Turns::all($a);

    expect($model->prompts())->toHaveCount(TurnLoop::MAX_RETURNED_ANSWERS + 1)
        ->and(returnedAtEnds())->toBe(range(0, TurnLoop::MAX_RETURNED_ANSWERS))
        ->and($turn->state)->toBe('done')
        ->and(TradesmanTestMode::$fellBack)->toBe([$turn->id])
        ->and(Turns::handoffs($a))->toEqual([Turns::handoff($turn, 'retry_limit', customerNotified: false)]);
});

it('zrušený tah po vrácené odpovědi model znovu nevolá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    TradesmanTestMode::$rebukes = ['Tohle neprošlo, napiš to znovu.'];
    // Řemeslník tah zruší, zatímco režim odpověď posuzuje.
    TradesmanTestMode::$finishing = fn (TurnEnd $end) => app(TurnJournal::class)->cancelRunning($end->turn->companyId, $end->turn->subjectType, $end->turn->subjectId, $end->turn->lastInputId);
    $model = FakeModel::swap([Reply::withText('Máš tam 9 000 Kč.'), Reply::withText('Tohle se nezavolá.')]);

    Turns::run($a, $room, AssistantMode::Tradesman);

    expect($model->remaining())->toBe(1)
        ->and(TradesmanTestMode::$ended)->toHaveCount(1)
        ->and(Turns::all($a)[0]->state)->toBe('cancelled')
        ->and(Turns::handoffs($a))->toBe([]);
});
