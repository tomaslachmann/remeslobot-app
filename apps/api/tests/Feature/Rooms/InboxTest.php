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
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rooms\BlockedSenders;
use Tests\Support\Rooms\WriteOutbound;

it('zpráva z neznámého čísla založí zákazníka a jeho místnost, další zpráva jde do téže', function () {
    [$a] = Firmy::dve();

    $prvni = Rooms::sms($a, '+420 731 000 111', 'Dobrý den, kape mi baterie.');
    $druha = Rooms::sms($a, '731000111', 'A ještě WC.');
    $zprava = Rooms::message($a, (string) $prvni->messageId);

    expect($prvni->senderPersonId)->toBe(People::messageFrom($a, '731000111'))
        ->and(People::load($a, (string) $prvni->senderPersonId)['roles'])->toBe(['customer'])
        ->and($druha->roomId)->toBe($prvni->roomId)
        ->and(Rooms::owners($a))->toBe([$prvni->senderPersonId])
        ->and($zprava->only(['room_id', 'author_person_id', 'channel', 'body', 'provider']))->toBe([
            'room_id' => $prvni->roomId,
            'author_person_id' => $prvni->senderPersonId,
            'channel' => 'sms',
            'body' => 'Dobrý den, kape mi baterie.',
            'provider' => 'telnyx',
        ])
        ->and($zprava->direction)->toBe(MessageDirection::Inbound)
        ->and($zprava->author_kind)->toBe(AuthorKind::Customer);
});

it('když poskytovatel pošle stejnou zprávu dvakrát, uloží se jednou', function () {
    [$a] = Firmy::dve();

    $prvni = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');
    $znovu = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');

    expect($prvni->duplicate)->toBeFalse()
        ->and($znovu->duplicate)->toBeTrue()
        ->and($znovu->messageId)->toBe($prvni->messageId)
        ->and($znovu->roomId)->toBe($prvni->roomId)
        ->and($znovu->senderPersonId)->toBe($prvni->senderPersonId)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(People::events($a, 'room.'))->toHaveCount(1);
});

it('zpráva ze skrytého nebo neplatného čísla se neztratí: má vlastní místnost bez člověka a nikoho nezaloží', function (?string $od) {
    [$a] = Firmy::dve();

    $zprava = Rooms::sms($a, $od, 'Volám kvůli podlaze, ozvěte se.');
    $druha = Rooms::sms($a, $od, 'Jiný člověk, taky skrytě.');

    expect($zprava->senderPersonId)->toBeNull()
        ->and(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBeNull()
        ->and(Rooms::message($a, (string) $zprava->messageId)->body)->toBe('Volám kvůli podlaze, ozvěte se.')
        // Dva neznámí lidé se nesmíchají v jedné místnosti.
        ->and($druha->roomId)->not->toBe($zprava->roomId)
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
    [$a] = Firmy::dve();

    $prvni = Rooms::sms($a, 'restricted', id: 'telnyx-anon-1');
    $znovu = Rooms::sms($a, 'restricted', id: 'telnyx-anon-1');

    expect($znovu->duplicate)->toBeTrue()
        ->and($znovu->messageId)->toBe($prvni->messageId)
        ->and(Rooms::owners($a))->toBe([null]);
});

it('když píše kontaktní osoba, autor je ona a zpráva je v místnosti zákazníka', function () {
    [$a] = Firmy::dve();
    $zakaznik = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');
    $kontakt = People::create($a, 'Jana Dvořáková', '+420 602 111 222');

    $zprava = Rooms::sms($a, '602 111 222', 'Za SVJ: klíče jsou u správce.', roomPersonId: $zakaznik);

    expect($zprava->senderPersonId)->toBe($kontakt)
        ->and(Rooms::message($a, (string) $zprava->messageId)->author_person_id)->toBe($kontakt)
        ->and(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBe($zakaznik)
        ->and(Rooms::sms($a, '777123456')->roomId)->toBe($zprava->roomId);
});

it('událost v logu obsahuje jen ID a kanál', function () {
    [$a] = Firmy::dve();

    $text = 'Jan Novák, Lipová 12, kape baterie.';
    $zprava = Rooms::sms($a, '+420 731 000 111', $text);
    $udalosti = People::events($a, 'room.');

    expect($udalosti)->toEqual([[
        'type' => 'room.message_received',
        'aggregate_id' => $zprava->messageId,
        'payload' => ['room_id' => $zprava->roomId, 'channel' => 'sms'],
    ]])->and($udalosti)->toContainNoPersonalData(['+420 731 000 111', 'Jan Novák', 'Lipová 12', $text]);
});

it('výloha zná odesílatele z relace: nepáruje podle čísla a zpráva jde do jeho místnosti', function () {
    [$a] = Firmy::dve();
    $zakaznik = People::create($a, null, '+420 731 000 111');
    $pocetUdalosti = count(People::events($a));

    $zprava = Rooms::receive($a, new IncomingMessage('storefront', 'storefront', 'relace-1:1', 'Chci nabídku na podlahu.', senderPersonId: $zakaznik));

    expect($zprava->senderPersonId)->toBe($zakaznik)
        ->and(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBe($zakaznik)
        ->and(Rooms::message($a, (string) $zprava->messageId)->channel)->toBe('storefront')
        ->and(People::events($a))->toHaveCount($pocetUdalosti);
});

it('e-mail páruje odesílatele podle adresy', function () {
    [$a] = Firmy::dve();
    $jan = People::run($a, new ResolveSender('email', 'jan@novak.cz'))->data['person_id'];

    $zprava = Rooms::receive($a, new IncomingMessage('email', 'postmark', '<abc@mail>', 'Dobrý den', senderAddress: 'Jan@Novak.CZ'));

    expect($zprava->senderPersonId)->toBe($jan);
});

it('číslo kolegy jde do jeho místnosti a zákazníkem se nestane', function () {
    [$a] = Firmy::dve();
    $kolega = People::create($a, 'Petr', '+420 602 111 222', [PersonRole::Colleague]);

    $zprava = Rooms::sms($a, '602111222');

    expect($zprava->senderPersonId)->toBe($kolega)
        ->and(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBe($kolega)
        ->and(People::load($a, $kolega)['roles'])->toBe(['colleague']);
});

it('odesílatele vyřazeného filtrem nespáruje a zprávu do místnosti neuloží', function () {
    [$a] = Firmy::dve();
    app()->instance(BlockedSenders::class, new BlockedSenders(['+420602111222'], 'private_contact'));
    app()->tag([BlockedSenders::class], RoomsServiceProvider::SENDER_SCREENS);

    $vyrazena = Rooms::sms($a, '602 111 222', 'Ahoj, tady máma.');
    $zakaznik = Rooms::sms($a, '731 000 111');

    expect($vyrazena->excludedBy)->toBe('private_contact')
        ->and($vyrazena->messageId)->toBeNull()
        ->and($zakaznik->excludedBy)->toBeNull()
        ->and(People::count($a))->toBe(1)
        ->and(People::count($a, 'room_messages'))->toBe(1)
        ->and(Rooms::owners($a))->toBe([$zakaznik->senderPersonId]);
});

it('neznámá kontaktní osoba, která píše za zákazníka, vznikne bez role zákazník', function () {
    [$a] = Firmy::dve();
    $zakaznik = People::create($a, 'SVJ Lipová 12', '+420 777 123 456');

    $zprava = Rooms::sms($a, '602 111 222', 'Za SVJ: klíče jsou u správce.', roomPersonId: $zakaznik);

    expect(People::load($a, (string) $zprava->senderPersonId)['roles'])->toBe([])
        ->and(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBe($zakaznik)
        ->and(Rooms::owners($a))->toBe([$zakaznik]);
});

it('aktér a druh autora z adaptéru se zapíšou (sdílení řemeslníkem)', function () {
    [$a] = Firmy::dve();
    $zakaznik = People::create($a, 'Jan Novák', '+420 777 123 456');
    $remeslnik = (string) Str::uuid7();

    $zprava = Rooms::receive($a, new IncomingMessage('share', 'app', 'share-1', 'Fotka od zákazníka', senderPersonId: $zakaznik, authorKind: AuthorKind::Tradesman), Actor::tradesman($a->id, $remeslnik));
    $prikaz = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', ReceiveMessage::class)->first(['actor_kind', 'actor_id']));

    expect(Rooms::message($a, (string) $zprava->messageId)->author_kind)->toBe(AuthorKind::Tradesman)
        ->and((array) $prikaz)->toBe(['actor_kind' => 'tradesman', 'actor_id' => $remeslnik]);
});

it('čas zprávy bere databáze, ne hodiny PHP: pořadí místnosti nezávisí na posunu hodin serverů', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $this->travel(-1)->days();
    $message = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    $this->travelBack();

    $createdAt = CompanyContext::run($a->id, fn () => DB::table('room_messages')->where('id', $message->messageId)->value('created_at'));

    expect(abs(CarbonImmutable::parse((string) $createdAt)->diffInSeconds(CarbonImmutable::parse((string) DB::scalar('select now()')))))->toBeLessThan(60);
});

it('čas zadaný při zápisu trigger přepíše a model po zápisu drží čas databáze', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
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
