<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Channels\Email\EmailSubject;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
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

    expect(EmailSubject::of($a->id))->toBe('Zpráva od firmy Hájek podlahy s.r.o.')
        ->and(EmailSubject::of($b->id))->toBe('Nová zpráva');
});
