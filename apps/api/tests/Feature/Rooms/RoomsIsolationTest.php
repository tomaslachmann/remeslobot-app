<?php

use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Actions\SettleQuarantine;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageRejected;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;

it('firma B nevidí místnosti ani zprávy firmy A', function () {
    [$a, $b] = Companies::two();
    Rooms::sms($a, '+420 731 000 111');
    Rooms::sms($a, 'anonymous');

    expect(People::count($b, 'rooms'))->toBe(0)
        ->and(People::count($b, 'room_messages'))->toBe(0)
        ->and(People::events($b, 'room.'))->toBe([])
        ->and(People::count($a, 'rooms'))->toBe(2);
});

it('firma A nepřijme zprávu za člověka firmy B: jeho ID u ní neexistuje (404)', function (string $field) {
    [$a, $b] = Companies::two();
    $personB = People::create($b, 'Jan Novák', '+420 777 123 456');

    expect(fn () => People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', ...[$field => $personB])))
        ->toThrow(ModelNotFoundException::class)
        ->and(People::count($a, 'rooms'))->toBe(0)
        ->and(People::count($b, 'rooms'))->toBe(0);
})->with(['authorPersonId', 'roomPersonId']);

it('ID člověka, které není UUID, je v akci 404 a v Inbox odmítnutí, ne chyba databáze', function (string $id) {
    [$a] = Companies::two();

    expect(fn () => People::run($a, new ReceiveMessage('storefront', 'storefront', 'relace-1:1', 'text', authorPersonId: $id)))
        ->toThrow(ModelNotFoundException::class)
        ->and(Rooms::receive($a, new IncomingMessage('storefront', 'storefront', 'relace-1:1', 'text', senderPersonId: $id))->rejected)
        ->toBe(MessageRejected::UNKNOWN_PERSON);
})->with(['neni-uuid', '', '1; drop table rooms']);

it('firma A neuloží karanténu zprávě firmy B: zpráva u ní neexistuje (404) a zůstane čekat', function (string $id) {
    [$a, $b] = Companies::two();
    $messageB = app(Inbox::class)->receive($b->id, new IncomingMessage('sms', 'telnyx', 'msg-1', 'Kape mi baterie.', senderAddress: '+420 777 123 456'));
    $target = $id === 'cizí' ? (string) $messageB->messageId : $id;

    expect(fn () => People::run($a, new SettleQuarantine($target, Extraction::failed()->toArray())))
        ->toThrow(ModelNotFoundException::class)
        ->and(Rooms::message($b, (string) $messageB->messageId)->quarantine)->toBe(Extraction::PENDING)
        ->and(People::events($a, 'room.'))->toBe([]);
})->with(['cizí', 'neni-uuid']);

it('stejné ID zprávy poskytovatele ve dvou firmách jsou dvě zprávy', function () {
    [$a, $b] = Companies::two();

    $messageA = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');
    $messageB = Rooms::sms($b, '+420 731 000 111', id: 'telnyx-msg-1');

    expect($messageB->duplicate)->toBeFalse()
        ->and($messageB->messageId)->not->toBe($messageA->messageId)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(People::count($b, 'room_messages'))->toBe(1);
});

it('složený cizí klíč odmítne místnost i zprávu s odkazem na záznam jiné firmy', function (string $link) {
    [$a, $b] = Companies::two();
    $messageA = Rooms::sms($a, '+420 731 000 111');
    $messageB = Rooms::sms($b, '+420 777 123 456');
    $message = fn (?string $roomId) => ['room_id' => $roomId, 'direction' => 'inbound', 'author_kind' => 'customer', 'channel' => 'sms', 'body' => 'x', 'provider' => 'telnyx', 'provider_message_id' => (string) Str::uuid7()];

    [$table, $row] = match ($link) {
        'místnost člověka B' => ['rooms', ['person_id' => $messageB->senderPersonId]],
        'zpráva v místnosti B' => ['room_messages', $message($messageB->roomId)],
        'autor z firmy B' => ['room_messages', [...$message($messageA->roomId), 'author_person_id' => $messageB->senderPersonId]],
        'identifikátor odesílatele z firmy B' => ['room_messages', [...$message($messageA->roomId), 'sender_identifier_id' => Rooms::message($b, (string) $messageB->messageId)->sender_identifier_id]],
    };

    expect(fn () => People::run($a, new InsertRow($table, ['id' => (string) Str::uuid7(), 'company_id' => $a->id, ...$row])))
        ->toThrow(QueryException::class, 'foreign key');
})->with(['místnost člověka B', 'zpráva v místnosti B', 'autor z firmy B', 'identifikátor odesílatele z firmy B']);

it('firma A neuloží u zprávy identifikátor odesílatele firmy B: u ní neexistuje, zpráva se zapíše bez něj', function () {
    [$a, $b] = Companies::two();
    $jan = People::create($a, 'Jan Novák', '+420 731 000 111');
    $messageB = Rooms::sms($b, '+420 777 123 456');
    $target = (string) Rooms::message($b, (string) $messageB->messageId)->sender_identifier_id;

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $jan, senderIdentifierId: $target));

    expect(Rooms::message($a, (string) $result->data['message_id'])->sender_identifier_id)->toBeNull();
});

it('identifikátor odesílatele, který není UUID, je 404 a nic se nezapíše', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan Novák', '+420 731 000 111');

    expect(fn () => People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $jan, senderIdentifierId: 'neni-uuid')))
        ->toThrow(ModelNotFoundException::class)
        ->and(People::count($a, 'room_messages'))->toBe(0);
});
