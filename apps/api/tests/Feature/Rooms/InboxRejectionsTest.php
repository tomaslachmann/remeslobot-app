<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageRejected;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;

it('zprávu s NUL odmítne dřív, než vznikne nový odesílatel', function (string $body, ?string $conversationKey) {
    [$company] = Companies::two();
    $counts = fn () => CompanyContext::run($company->id, fn () => [
        'persons' => DB::table('persons')->count(),
        'action_invocations' => DB::table('action_invocations')->count(),
        'domain_events' => DB::table('domain_events')->count(),
    ]);
    $before = $counts();

    $received = Rooms::receive($company, new IncomingMessage(
        'sms', 'telnyx', 'msg-1', $body, senderAddress: '+420777999888', conversationKey: $conversationKey,
    ));

    expect($received->rejected)->toBe('invalid_input')
        ->and($received->messageId)->toBeNull()
        ->and($counts())->toBe($before);
})->with([
    'tělo zprávy' => ["Dob\0rý", null],
    'klíč rozhovoru' => ['Dobrý den', "call\0id"],
]);

it('NUL v adrese odesílatele zprávu nezahodí', function () {
    [$company] = Companies::two();

    $received = Rooms::sms($company, "+420777\0999888", 'Dobrý den');

    expect($received->rejected)->toBeNull()
        ->and($received->senderPersonId)->toBeNull()
        ->and(Rooms::message($company, (string) $received->messageId)->body)->toBe('Dobrý den');
});

it('kolize ID zprávy poskytovatele dvou různých odesílatelů: druhá se odmítne a první zůstane', function () {
    [$a] = Companies::two();
    $first = Rooms::sms($a, '+420 731 000 111', 'Kape baterie.', id: 'relace-1:1');

    $second = Rooms::sms($a, '+420 602 111 222', 'Chci podlahu.', id: 'relace-1:1');

    expect($second->rejected)->toBe(MessageRejected::PROVIDER_MESSAGE_CONFLICT)
        ->and($second->messageId)->toBeNull()
        ->and($second->roomId)->toBeNull()
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(Rooms::message($a, (string) $first->messageId)->body)->toBe('Kape baterie.');
});

it('stejné ID zprávy s jiným obsahem nebo kanálem je kolize, ne opakované doručení', function (string $channel, string $text) {
    [$a] = Companies::two();
    Rooms::sms($a, '+420 731 000 111', 'Kape baterie.', id: 'msg-1');

    $again = Rooms::receive($a, new IncomingMessage($channel, 'telnyx', 'msg-1', $text, senderAddress: '+420 731 000 111'));

    expect($again->rejected)->toBe(MessageRejected::PROVIDER_MESSAGE_CONFLICT);
})->with([
    'jiný text' => ['sms', 'Úplně jiná zpráva.'],
    'jiný kanál' => ['phone', 'Kape baterie.'],
]);

it('akce sama pozná kolizi ID pod zámkem (pojistka proti souběhu)', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan', '+420 731 000 111');
    $petr = People::create($a, 'Petr', '+420 602 111 222');
    People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $jan));

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $petr));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toBe(['code' => MessageRejected::PROVIDER_MESSAGE_CONFLICT])
        ->and(People::count($a, 'room_messages'))->toBe(1);
});

it('opakované doručení nic nezapíše, ani příkaz s osobními údaji', function () {
    [$a] = Companies::two();
    Rooms::sms($a, '+420 731 000 111', id: 'msg-1');
    $commands = Rooms::invocations($a);

    $again = Rooms::sms($a, '+420 731 000 111', id: 'msg-1');

    expect($again->duplicate)->toBeTrue()
        ->and(Rooms::invocations($a))->toBe($commands);
});

it('neznámý člověk místnosti se odmítne dřív, než vznikne odesílatel; opakování se správným ID zprávu uloží', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');
    $missing = (string) Str::uuid7();

    $rejected = Rooms::sms($a, '602 111 222', id: 'msg-1', roomPersonId: $missing);
    $people = People::count($a);
    $again = Rooms::sms($a, '602 111 222', id: 'msg-1', roomPersonId: $customer);

    expect($rejected->rejected)->toBe(MessageRejected::UNKNOWN_PERSON)
        ->and($rejected->rejectionData)->toBe(['field' => 'room_person_id'])
        ->and($people)->toBe(1)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and($again->duplicate)->toBeFalse()
        ->and(Rooms::room($a, (string) $again->roomId)->person_id)->toBe($customer);
});

it('neznámý kanál a chybějící ID poskytovatele se odmítnou v Inbox i v akci a nic se nezapíše', function (string $channel, string $provider, string $id, string $code) {
    [$a] = Companies::two();

    $inbox = Rooms::receive($a, new IncomingMessage($channel, $provider, $id, 'text', senderAddress: '731000111'));
    $action = People::run($a, new ReceiveMessage($channel, $provider, $id, 'text'));

    expect($inbox->rejected)->toBe($code)
        ->and($action->outcome)->toBe(Outcome::Rejected)
        ->and($action->data['code'])->toBe($code)
        ->and(People::count($a))->toBe(0)
        ->and(People::count($a, 'rooms'))->toBe(0);
})->with([
    'neznámý kanál' => ['fax', 'x', '1', MessageRejected::UNKNOWN_CHANNEL],
    'bez ID zprávy' => ['sms', 'telnyx', ' ', MessageRejected::MISSING_PROVIDER_MESSAGE_ID],
    'bez poskytovatele' => ['sms', '', '1', MessageRejected::MISSING_PROVIDER_MESSAGE_ID],
]);

it('Inbox ve vnější transakci odmítne běžet: příkazy by nebyly samostatné transakce', function () {
    [$a] = Companies::two();

    expect(fn () => DB::transaction(fn () => Rooms::sms($a, '+420 731 000 111')))
        ->toThrow(LogicException::class, 'nesmí běžet uvnitř jiné');
});

it('příchozí zprávu nepíše parťák: autor assistant se odmítne v Inbox i v akci', function () {
    [$a] = Companies::two();

    $inbox = Rooms::receive($a, new IncomingMessage('sms', 'telnyx', 'msg-1', 'text', senderAddress: '731000111', authorKind: AuthorKind::Assistant));
    $action = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorKind: AuthorKind::Assistant));

    expect($inbox->rejected)->toBe(MessageRejected::ASSISTANT_AUTHOR)
        ->and($action->data['code'])->toBe(MessageRejected::ASSISTANT_AUTHOR)
        ->and(People::count($a))->toBe(0)
        ->and(People::count($a, 'room_messages'))->toBe(0);
});

it('aktér bez firmy nebo z jiné firmy zprávu nevloží', function (string $who) {
    [$a, $b] = Companies::two();
    $actor = $who === 'uživatel' ? Actor::user((string) Str::uuid7()) : Actor::system($b->id);

    expect(fn () => Rooms::receive($a, new IncomingMessage('sms', 'telnyx', 'msg-1', 'text', senderAddress: '731000111'), $actor))
        ->toThrow(LogicException::class, 'musí být z firmy')
        ->and(People::count($a))->toBe(0)
        ->and(People::count($b))->toBe(0);
})->with(['uživatel', 'jiná firma']);
