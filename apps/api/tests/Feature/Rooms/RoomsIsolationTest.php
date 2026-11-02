<?php

use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageRejected;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

it('firma B nevidí místnosti ani zprávy firmy A', function () {
    [$a, $b] = Firmy::dve();
    Rooms::sms($a, '+420 731 000 111');
    Rooms::sms($a, 'anonymous');

    expect(People::count($b, 'rooms'))->toBe(0)
        ->and(People::count($b, 'room_messages'))->toBe(0)
        ->and(People::events($b, 'room.'))->toBe([])
        ->and(People::count($a, 'rooms'))->toBe(2);
});

it('firma A nepřijme zprávu za člověka firmy B: jeho ID u ní neexistuje (404)', function (string $pole) {
    [$a, $b] = Firmy::dve();
    $clovekB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', ...[$pole => $clovekB])))
        ->toThrow(ModelNotFoundException::class)
        ->and(People::count($a, 'rooms'))->toBe(0)
        ->and(People::count($b, 'rooms'))->toBe(0);
})->with(['authorPersonId', 'roomPersonId']);

it('ID člověka, které není UUID, je v akci 404 a v Inbox odmítnutí, ne chyba databáze', function (string $id) {
    [$a] = Firmy::dve();

    expect(fn () => People::run($a, new ReceiveMessage('storefront', 'storefront', 'relace-1:1', 'text', authorPersonId: $id)))
        ->toThrow(ModelNotFoundException::class)
        ->and(Rooms::receive($a, new IncomingMessage('storefront', 'storefront', 'relace-1:1', 'text', senderPersonId: $id))->rejected)
        ->toBe(MessageRejected::UNKNOWN_PERSON);
})->with(['neni-uuid', '', '1; drop table rooms']);

it('stejné ID zprávy poskytovatele ve dvou firmách jsou dvě zprávy', function () {
    [$a, $b] = Firmy::dve();

    $zA = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');
    $zB = Rooms::sms($b, '+420 731 000 111', id: 'telnyx-msg-1');

    expect($zB->duplicate)->toBeFalse()
        ->and($zB->messageId)->not->toBe($zA->messageId)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(People::count($b, 'room_messages'))->toBe(1);
});

it('složený cizí klíč odmítne místnost i zprávu s odkazem na záznam jiné firmy', function (string $odkaz) {
    [$a, $b] = Firmy::dve();
    $zpravaA = Rooms::sms($a, '+420 731 000 111');
    $zpravaB = Rooms::sms($b, '+420 777 123 456');
    $zprava = fn (?string $roomId) => ['room_id' => $roomId, 'direction' => 'inbound', 'author_kind' => 'customer', 'channel' => 'sms', 'body' => 'x', 'provider' => 'telnyx', 'provider_message_id' => (string) Str::uuid7()];

    [$tabulka, $radek] = match ($odkaz) {
        'místnost člověka B' => ['rooms', ['person_id' => $zpravaB->senderPersonId]],
        'zpráva v místnosti B' => ['room_messages', $zprava($zpravaB->roomId)],
        'autor z firmy B' => ['room_messages', [...$zprava($zpravaA->roomId), 'author_person_id' => $zpravaB->senderPersonId]],
    };

    expect(fn () => People::run($a, new VlozRadek($tabulka, ['id' => (string) Str::uuid7(), 'company_id' => $a->id, ...$radek])))
        ->toThrow(QueryException::class, 'foreign key');
})->with(['místnost člověka B', 'zpráva v místnosti B', 'autor z firmy B']);
