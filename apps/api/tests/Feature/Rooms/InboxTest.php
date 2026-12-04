<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rooms\BlockedSenders;
use Tests\Support\Rooms\WriteOutbound;

it('zpráva z neznámého čísla založí zákazníka a jeho místnost, další zpráva jde do téže', function () {
    [$a] = Companies::two();

    $first = Rooms::sms($a, '+420 731 000 111', 'Dobrý den, kape mi baterie.');
    $second = Rooms::sms($a, '731000111', 'A ještě WC.');
    $message = Rooms::message($a, (string) $first->messageId);

    expect($first->senderPersonId)->toBe(People::messageFrom($a, '731000111'))
        ->and(People::load($a, (string) $first->senderPersonId)['roles'])->toBe(['customer'])
        ->and($second->roomId)->toBe($first->roomId)
        ->and(Rooms::owners($a))->toBe([$first->senderPersonId])
        ->and($message->only(['room_id', 'author_person_id', 'channel', 'body', 'provider']))->toBe([
            'room_id' => $first->roomId,
            'author_person_id' => $first->senderPersonId,
            'channel' => 'sms',
            'body' => 'Dobrý den, kape mi baterie.',
            'provider' => 'telnyx',
        ])
        ->and($message->direction)->toBe(MessageDirection::Inbound)
        ->and($message->author_kind)->toBe(AuthorKind::Customer);
});

it('když poskytovatel pošle stejnou zprávu dvakrát, uloží se jednou', function () {
    [$a] = Companies::two();

    $first = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');
    $again = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');

    expect($first->duplicate)->toBeFalse()
        ->and($again->duplicate)->toBeTrue()
        ->and($again->messageId)->toBe($first->messageId)
        ->and($again->roomId)->toBe($first->roomId)
        ->and($again->senderPersonId)->toBe($first->senderPersonId)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        // Příjem a karanténa (#1758), opakování nic nepřidá.
        ->and(array_column(People::events($a, 'room.'), 'type'))->toBe(['room.message_received', 'room.message_screened']);
});

it('zpráva ze skrytého nebo neplatného čísla se neztratí: má vlastní místnost bez člověka a nikoho nezaloží', function (?string $from) {
    [$a] = Companies::two();

    $message = Rooms::sms($a, $from, 'Volám kvůli podlaze, ozvěte se.');
    $second = Rooms::sms($a, $from, 'Jiný člověk, taky skrytě.');

    expect($message->senderPersonId)->toBeNull()
        ->and(Rooms::room($a, (string) $message->roomId)->person_id)->toBeNull()
        ->and(Rooms::message($a, (string) $message->messageId)->body)->toBe('Volám kvůli podlaze, ozvěte se.')
        // Dva neznámí lidé se nesmíchají v jedné místnosti.
        ->and($second->roomId)->not->toBe($message->roomId)
        ->and(Rooms::owners($a))->toBe([null, null])
        ->and(People::count($a))->toBe(0)
        ->and(People::events($a))->toBe([]);
})->with([
    'skryté číslo' => ['anonymous'],
    'bez čísla' => [null],
    'prázdné číslo' => [''],
    'krátké číslo' => ['1234'],
]);

it('opakovaná zpráva ze skrytého čísla se uloží jednou a druhou místnost nezaloží', function () {
    [$a] = Companies::two();

    $first = Rooms::sms($a, 'restricted', id: 'telnyx-anon-1');
    $again = Rooms::sms($a, 'restricted', id: 'telnyx-anon-1');

    expect($again->duplicate)->toBeTrue()
        ->and($again->messageId)->toBe($first->messageId)
        ->and(Rooms::owners($a))->toBe([null]);
});

it('když píše kontaktní osoba, autor je ona a zpráva je v místnosti zákazníka', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');
    $contact = People::create($a, 'Jana Dvořáková', '+420 602 111 222');

    $message = Rooms::sms($a, '602 111 222', 'Za SVJ: klíče jsou u správce.', roomPersonId: $customer);

    expect($message->senderPersonId)->toBe($contact)
        ->and(Rooms::message($a, (string) $message->messageId)->author_person_id)->toBe($contact)
        ->and(Rooms::room($a, (string) $message->roomId)->person_id)->toBe($customer)
        ->and(Rooms::sms($a, '777123456')->roomId)->toBe($message->roomId);
});

it('události příjmu a karantény obsahují jen ID a kanál', function () {
    [$a] = Companies::two();

    $text = 'Jan Novák, Lipová 12, kape baterie.';
    $message = Rooms::sms($a, '+420 731 000 111', $text);
    $events = People::events($a, 'room.');
    $payload = ['room_id' => $message->roomId, 'channel' => 'sms'];

    expect($events)->toEqual([
        ['type' => 'room.message_received', 'aggregate_id' => $message->messageId, 'payload' => $payload],
        ['type' => 'room.message_screened', 'aggregate_id' => $message->messageId, 'payload' => $payload],
    ])->and($events)->toContainNoPersonalData(['+420 731 000 111', 'Jan Novák', 'Lipová 12', $text]);
});

it('výloha zná odesílatele z relace: nepáruje podle čísla a zpráva jde do jeho místnosti', function () {
    [$a] = Companies::two();
    $customer = People::create($a, null, '+420 731 000 111');
    $eventCount = count(People::events($a));

    $message = Rooms::receive($a, new IncomingMessage('storefront', 'storefront', 'relace-1:1', 'Chci nabídku na podlahu.', senderPersonId: $customer));

    expect($message->senderPersonId)->toBe($customer)
        ->and(Rooms::room($a, (string) $message->roomId)->person_id)->toBe($customer)
        ->and(Rooms::message($a, (string) $message->messageId)->channel)->toBe('storefront')
        ->and(People::events($a))->toHaveCount($eventCount);
});

it('e-mail páruje odesílatele podle adresy', function () {
    [$a] = Companies::two();
    $jan = People::run($a, new ResolveSender('email', 'jan@novak.cz'))->data['person_id'];

    $message = Rooms::receive($a, new IncomingMessage('email', 'postmark', '<abc@mail>', 'Dobrý den', senderAddress: 'Jan@Novak.CZ'));

    expect($message->senderPersonId)->toBe($jan);
});

it('číslo kolegy jde do jeho místnosti a zákazníkem se nestane', function () {
    [$a] = Companies::two();
    $colleague = People::create($a, 'Petr', '+420 602 111 222', [PersonRole::Colleague]);

    $message = Rooms::sms($a, '602111222');

    expect($message->senderPersonId)->toBe($colleague)
        ->and(Rooms::room($a, (string) $message->roomId)->person_id)->toBe($colleague)
        ->and(People::load($a, $colleague)['roles'])->toBe(['colleague']);
});

it('odesílatele vyřazeného filtrem nespáruje a zprávu do místnosti neuloží', function () {
    [$a] = Companies::two();
    app()->instance(BlockedSenders::class, new BlockedSenders(['+420602111222']));
    app()->tag([BlockedSenders::class], RoomsServiceProvider::SENDER_SCREENS);

    $excluded = Rooms::sms($a, '602 111 222', 'Ahoj, tady máma.');
    $customer = Rooms::sms($a, '731 000 111');

    expect($excluded->excludedBy)->toBe('test_blocked')
        ->and($excluded->messageId)->toBeNull()
        ->and($customer->excludedBy)->toBeNull()
        ->and(People::count($a))->toBe(1)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(Rooms::owners($a))->toBe([$customer->senderPersonId]);
});

it('neznámá kontaktní osoba, která píše za zákazníka, vznikne bez role zákazník', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');

    $message = Rooms::sms($a, '602 111 222', 'Za SVJ: klíče jsou u správce.', roomPersonId: $customer);

    expect(People::load($a, (string) $message->senderPersonId)['roles'])->toBe([])
        ->and(Rooms::room($a, (string) $message->roomId)->person_id)->toBe($customer)
        ->and(Rooms::owners($a))->toBe([$customer]);
});

it('aktér a druh autora z adaptéru se zapíšou (sdílení řemeslníkem)', function () {
    [$a] = Companies::two();
    $customer = People::create($a, 'Jan Novák', '+420 777 123 456');
    $tradesman = (string) Str::uuid7();

    $message = Rooms::receive($a, new IncomingMessage('share', 'app', 'share-1', 'Fotka od zákazníka', senderPersonId: $customer, authorKind: AuthorKind::Tradesman), Actor::tradesman($a->id, $tradesman));
    $command = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', ReceiveMessage::class)->first(['actor_kind', 'actor_id']));

    expect(Rooms::message($a, (string) $message->messageId)->author_kind)->toBe(AuthorKind::Tradesman)
        ->and((array) $command)->toBe(['actor_kind' => 'tradesman', 'actor_id' => $tradesman]);
});

it('čas zprávy bere databáze, ne hodiny PHP: pořadí místnosti nezávisí na posunu hodin serverů', function () {
    $a = Companies::create('Hájek instalatérství');
    $this->travel(-1)->days();
    $message = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $this->travelBack();

    $createdAt = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('id', $message->messageId)->value('created_at'));

    expect(abs(CarbonImmutable::parse((string) $createdAt)->diffInSeconds(CarbonImmutable::parse((string) DB::scalar('select now()')))))->toBeLessThan(60);
});

it('čas zadaný při zápisu trigger přepíše a model po zápisu drží čas databáze', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Kape mi baterie.')->roomId;
    $now = fn () => CarbonImmutable::parse((string) DB::scalar('select now()'));
    $this->travel(-1)->days();

    // Zadaný čas (import s časem poskytovatele) trigger přepíše: patří do vlastního sloupce.
    $written = app(Actions::class)->run(Actor::assistant($a->id), new WriteOutbound($room, 'sms', 'Ozvu se.', 'reply', createdAt: '2020-01-01 00:00:00+00'), 'test:clock');
    $this->travelBack();
    $stored = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('id', $written->data['message_id'])->value('created_at'));

    expect(CarbonImmutable::parse((string) $written->data['created_at'])->equalTo(CarbonImmutable::parse((string) $stored)))->toBeTrue()
        ->and(abs(CarbonImmutable::parse((string) $stored)->diffInSeconds($now())))->toBeLessThan(60);
});
