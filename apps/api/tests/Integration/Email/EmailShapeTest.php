<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\Channels\Email\EmailSubject;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Podoba e-mailu (#2006): pevný předmět s názvem firmy, tělo je text zprávy; oznámení AI nese jen zpráva parťáka,
 * „Píšu sám“ odejde beze změny a bez čehokoli od parťáka. Totéž tělo jde SMS (podpis se skládá jednou, ne podle kanálu).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zpráva parťáka | předmět „Zpráva od firmy …“, tělo začíná oznámením AI |
 * | „Píšu sám“ | stejný předmět, tělo přesně jako napsal, bez oznámení AI |
 * | název firmy se zalomením | předmět zůstane na jednom řádku |
 * | firma bez jména | předmět „Nová zpráva“ |
 * | dlouhý název firmy | předmět nejvýš 120 znaků, zkrácený na hranici znaku |
 * | první zpráva řemeslníka do e-mailové místnosti | tělo s podpisem „jméno, firma“, bez oznámení AI |
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::at('2026-11-03 10:00'));

afterEach(fn () => Outbound::resetClock());

/** Zákaznice napsala e-mailem; vrátí místnost a ID její zprávy. */
function shapeCustomer(Company $company): array
{
    $received = Rooms::receive($company, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: 'jana.novakova@example.cz'));

    return ['room' => (string) $received->roomId, 'input' => (string) $received->messageId];
}

it('zpráva parťáka: pevný předmět s firmou a tělo s oznámením AI', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);

    Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Handoff, $customer['input']));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = app(FakeEmailSender::class)->sent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->subject)->toBe('Zpráva od firmy Hájek podlahy')
        ->and($sent[0]->text)->toStartWith('Dobrý den, jsem ')->toContain('AI asistent');
});

it('Píšu sám: stejný předmět, tělo přesně jako napsal, bez oznámení AI', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = shapeCustomer($a);
    $text = "Dobrý den,\nzítra v 8 jsem u vás. Jan";

    CompanyContext::run($a->id, fn () => app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], $text, 'email', 'key-'.Str::uuid7()));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = app(FakeEmailSender::class)->sent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toBeInstanceOf(EmailMessage::class)
        ->and($sent[0]->subject)->toBe('Zpráva od firmy Hájek podlahy')
        ->and($sent[0]->text)->toBe($text);
});

it('název firmy se zalomením nebo prázdný nerozbije hlavičku', function () {
    $a = Companies::create("Hájek\r\npodlahy\t s.r.o. ");
    $b = Companies::create('   ');
    $c = Companies::create("Hájek\u{202E}podlahy\u{200B}s.r.o.");

    expect(EmailSubject::of($a->id))->toBe('Zpráva od firmy Hájek podlahy s.r.o.')
        ->and(EmailSubject::of($b->id))->toBe('Nová zpráva')
        ->and(EmailSubject::of($c->id))->toBe('Zpráva od firmy Hájek podlahy s.r.o.');
});

it('dlouhý název firmy: předmět se zkrátí na hranici znaku, ne bajtu', function () {
    $a = Companies::create(str_repeat('Žlutý kůň ', 25));
    $subject = EmailSubject::of($a->id);

    expect(mb_strlen($subject))->toBe(EmailSubject::MAX_LENGTH)
        ->and($subject)->toStartWith('Zpráva od firmy Žlutý kůň')->toEndWith('…')
        ->and(mb_check_encoding($subject, 'UTF-8'))->toBeTrue();
});

it('první zpráva řemeslníka do e-mailové místnosti: tělo nese podpis „jméno, firma“ a žádné oznámení AI', function () {
    $a = Companies::create('Hájek podlahy');
    $userId = Proposals::namedTradesman($a, 'Jan Hájek');
    $personId = (string) People::run($a, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer]))->data['person_id'];
    People::run($a, new AddPersonIdentifier($personId, 'email', 'jana.novakova@example.cz'));
    $room = (string) CompanyActions::run($a, new OpenPersonRoom($personId))->data['room_id'];

    // Podpis vzniká při psaní textu (#1975), při odeslání se nepřidává nic.
    $text = CompanyContext::run($a->id, fn () => app(FirstContact::class)->signed($room, $userId, 'Dobrý den, ozývám se.'));
    CompanyContext::run($a->id, fn () => app(TradesmanMessages::class)->write(Actor::tradesman($a->id, $userId), $room, $text, 'email', 'key-'.Str::uuid7()));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = app(FakeEmailSender::class)->sent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->text)->toBe("Dobrý den, ozývám se.\n\nJan Hájek, Hájek podlahy")
        ->and($sent[0]->text)->not->toContain('AI asistent');
});
