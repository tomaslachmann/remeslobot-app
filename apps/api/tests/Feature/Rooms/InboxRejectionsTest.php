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
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

it('zprávu s NUL odmítne dřív, než vznikne nový odesílatel', function () {
    [$company] = Firmy::dve();
    $counts = fn () => CompanyContext::run($company->id, fn () => [
        'persons' => DB::table('persons')->count(),
        'action_invocations' => DB::table('action_invocations')->count(),
        'domain_events' => DB::table('domain_events')->count(),
    ]);
    $before = $counts();

    $received = Rooms::sms($company, '+420777999888', "Dob\0rý");

    expect($received->rejected)->toBe('invalid_input')
        ->and($received->messageId)->toBeNull()
        ->and($counts())->toBe($before);
});

it('kolize ID zprávy poskytovatele dvou různých odesílatelů: druhá se odmítne a první zůstane', function () {
    [$a] = Firmy::dve();
    $prvni = Rooms::sms($a, '+420 731 000 111', 'Kape baterie.', id: 'relace-1:1');

    $druha = Rooms::sms($a, '+420 602 111 222', 'Chci podlahu.', id: 'relace-1:1');

    expect($druha->rejected)->toBe(MessageRejected::PROVIDER_MESSAGE_CONFLICT)
        ->and($druha->messageId)->toBeNull()
        ->and($druha->roomId)->toBeNull()
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(Rooms::message($a, (string) $prvni->messageId)->body)->toBe('Kape baterie.');
});

it('stejné ID zprávy s jiným obsahem nebo kanálem je kolize, ne opakované doručení', function (string $kanal, string $text) {
    [$a] = Firmy::dve();
    Rooms::sms($a, '+420 731 000 111', 'Kape baterie.', id: 'msg-1');

    $znovu = Rooms::receive($a, new IncomingMessage($kanal, 'telnyx', 'msg-1', $text, senderAddress: '+420 731 000 111'));

    expect($znovu->rejected)->toBe(MessageRejected::PROVIDER_MESSAGE_CONFLICT);
})->with([
    'jiný text' => ['sms', 'Úplně jiná zpráva.'],
    'jiný kanál' => ['phone', 'Kape baterie.'],
]);

it('akce sama pozná kolizi ID pod zámkem (pojistka proti souběhu)', function () {
    [$a] = Firmy::dve();
    $jan = People::create($a, 'Jan', '+420 731 000 111');
    $petr = People::create($a, 'Petr', '+420 602 111 222');
    People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $jan));

    $vysledek = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $petr));

    expect($vysledek->outcome)->toBe(Outcome::Rejected)
        ->and($vysledek->data)->toBe(['code' => MessageRejected::PROVIDER_MESSAGE_CONFLICT])
        ->and(People::count($a, 'room_messages'))->toBe(1);
});

it('opakované doručení nic nezapíše, ani příkaz s osobními údaji', function () {
    [$a] = Firmy::dve();
    Rooms::sms($a, '+420 731 000 111', id: 'msg-1');
    $prikazu = Rooms::invocations($a);

    $znovu = Rooms::sms($a, '+420 731 000 111', id: 'msg-1');

    expect($znovu->duplicate)->toBeTrue()
        ->and(Rooms::invocations($a))->toBe($prikazu);
});

it('neznámý člověk místnosti se odmítne dřív, než vznikne odesílatel; opakování se správným ID zprávu uloží', function () {
    [$a] = Firmy::dve();
    $zakaznik = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');
    $neexistuje = (string) Str::uuid7();

    $odmitnuta = Rooms::sms($a, '602 111 222', id: 'msg-1', roomPersonId: $neexistuje);
    $lidi = People::count($a);
    $znovu = Rooms::sms($a, '602 111 222', id: 'msg-1', roomPersonId: $zakaznik);

    expect($odmitnuta->rejected)->toBe(MessageRejected::UNKNOWN_PERSON)
        ->and($odmitnuta->rejectionData)->toBe(['field' => 'room_person_id'])
        ->and($lidi)->toBe(1)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and($znovu->duplicate)->toBeFalse()
        ->and(Rooms::room($a, (string) $znovu->roomId)->person_id)->toBe($zakaznik);
});

it('neznámý kanál a chybějící ID poskytovatele se odmítnou v Inbox i v akci a nic se nezapíše', function (string $kanal, string $poskytovatel, string $id, string $kod) {
    [$a] = Firmy::dve();

    $inbox = Rooms::receive($a, new IncomingMessage($kanal, $poskytovatel, $id, 'text', senderAddress: '731000111'));
    $akce = People::run($a, new ReceiveMessage($kanal, $poskytovatel, $id, 'text'));

    expect($inbox->rejected)->toBe($kod)
        ->and($akce->outcome)->toBe(Outcome::Rejected)
        ->and($akce->data['code'])->toBe($kod)
        ->and(People::count($a))->toBe(0)
        ->and(People::count($a, 'rooms'))->toBe(0);
})->with([
    'neznámý kanál' => ['fax', 'x', '1', MessageRejected::UNKNOWN_CHANNEL],
    'bez ID zprávy' => ['sms', 'telnyx', ' ', MessageRejected::MISSING_PROVIDER_MESSAGE_ID],
    'bez poskytovatele' => ['sms', '', '1', MessageRejected::MISSING_PROVIDER_MESSAGE_ID],
]);

it('Inbox ve vnější transakci odmítne běžet: příkazy by nebyly samostatné transakce', function () {
    [$a] = Firmy::dve();

    expect(fn () => DB::transaction(fn () => Rooms::sms($a, '+420 731 000 111')))
        ->toThrow(LogicException::class, 'nesmí běžet uvnitř jiné');
});

it('příchozí zprávu nepíše parťák: autor assistant se odmítne v Inbox i v akci', function () {
    [$a] = Firmy::dve();

    $inbox = Rooms::receive($a, new IncomingMessage('sms', 'telnyx', 'msg-1', 'text', senderAddress: '731000111', authorKind: AuthorKind::Assistant));
    $akce = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorKind: AuthorKind::Assistant));

    expect($inbox->rejected)->toBe(MessageRejected::ASSISTANT_AUTHOR)
        ->and($akce->data['code'])->toBe(MessageRejected::ASSISTANT_AUTHOR)
        ->and(People::count($a))->toBe(0)
        ->and(People::count($a, 'room_messages'))->toBe(0);
});

it('aktér bez firmy nebo z jiné firmy zprávu nevloží', function (string $kdo) {
    [$a, $b] = Firmy::dve();
    $actor = $kdo === 'uživatel' ? Actor::user((string) Str::uuid7()) : Actor::system($b->id);

    expect(fn () => Rooms::receive($a, new IncomingMessage('sms', 'telnyx', 'msg-1', 'text', senderAddress: '731000111'), $actor))
        ->toThrow(LogicException::class, 'musí být z firmy')
        ->and(People::count($a))->toBe(0)
        ->and(People::count($b))->toBe(0);
})->with(['uživatel', 'jiná firma']);
