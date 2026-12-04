<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\Sms\SmsTransport;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Odpověď SMS jde na číslo, ze kterého zákazník psal, a jen na číslo, na které jde SMS (#1037). Šev 1: příjem přes
 * `Inbox`, odeslání přes hranici odchozích zpráv a dispečer s fake ovladačem SMS.
 *
 * | Situace | Kam jde SMS |
 * |---|---|
 * | dvě mobilní čísla, psal z druhého | na druhé |
 * | psal SMS z pevné linky | na ni |
 * | jen pevná linka, ze které SMS nepsal (volal, nebo přišla odjinud) | nikam: SMS se nenabídne, `no_sms_number` (i celou cestou přes dispečer) |
 * | volal z pevné linky a má mobil | na mobil |
 * | zahájená zpráva bez odpovědi | nejstarší číslo, na které jde SMS |
 * | výloha | identifikátor se neukládá, beze změny |
 */

const SMS_REPLY_FIRST = '+420731000111';

const SMS_REPLY_SECOND = '+420602111222';

const SMS_REPLY_LANDLINE = '+420212345678';

/** Odpověď parťáka na zprávu `$inputId` v místnosti `$roomId`, rozeslaná dispečerem; vrátí čísla odeslaných SMS. */
function smsReplyDispatch(Company $company, string $roomId, string $inputId): array
{
    Outbound::queued($company, Outbound::send($company, $roomId, new HandoffTemplate, InitiatedBy::Handoff, $inputId));
    Outbound::dispatch('2026-11-03 10:30');

    return array_column(Outbound::sms(), 'phone');
}

/** Nabízené kanály odpovědi v místnosti. */
function smsReplyOffer(Company $company, string $roomId): array
{
    return CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->offer($roomId))->channels;
}

/** Zpráva místnosti odpovídající na `$replyTo` přímo modulem odeslání SMS, jak ji pošle dispečer ({@see Addressee::of()}). */
function smsReplyTransport(Company $company, string $roomId, ?string $replyTo): DispatchResult
{
    return app(SmsTransport::class)->send(Addressee::of(new RoomMessage([
        'company_id' => $company->id, 'id' => (string) Str::uuid7(), 'room_id' => $roomId,
        'reply_to_id' => $replyTo, 'body' => 'Dobrý den', 'attempt' => 1,
    ])));
}

/** Řádek `person_identifiers` s číslem `$phone`. */
function smsReplyIdentifier(Company $company, string $phone): string
{
    return CompanyContext::run($company->id, fn () => PersonIdentifier::query()->where('value_normalized', $phone)->value('id'));
}

beforeEach(fn () => Outbound::at('2026-11-03 10:00'));

it('zákazník se dvěma čísly napíše z druhého: zpráva si pamatuje druhé a odpověď na něj odejde', function () {
    $a = Companies::create('Hájek podlahy');
    $person = People::create($a, 'Jan Novák', SMS_REPLY_FIRST);
    People::run($a, new AddPersonIdentifier($person, 'phone', SMS_REPLY_SECOND));

    $received = Rooms::sms($a, '602 111 222');

    expect(Rooms::message($a, (string) $received->messageId)->sender_identifier_id)->toBe(smsReplyIdentifier($a, SMS_REPLY_SECOND))
        ->and(smsReplyDispatch($a, (string) $received->roomId, (string) $received->messageId))->toBe([SMS_REPLY_SECOND]);
});

it('zákazník napsal SMS z pevné linky: SMS se nabídne a odpověď na ni odejde, i zahájená zpráva bez odpovědi', function () {
    $a = Companies::create('Hájek podlahy');
    $received = Rooms::sms($a, SMS_REPLY_LANDLINE);

    expect(smsReplyOffer($a, (string) $received->roomId))->toContain('sms')
        ->and(smsReplyDispatch($a, (string) $received->roomId, (string) $received->messageId))->toBe([SMS_REPLY_LANDLINE]);

    Outbound::queued($a, Outbound::send($a, (string) $received->roomId, new HandoffTemplate, InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 11:00');

    expect(array_column(Outbound::sms(), 'phone'))->toBe([SMS_REPLY_LANDLINE, SMS_REPLY_LANDLINE]);
});

it('člověk jen s pevnou linkou, ze které SMS nepsal: SMS se nenabídne a zpráva neodejde (no_sms_number)', function (string $channel) {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, $channel, SMS_REPLY_LANDLINE);

    $result = smsReplyTransport($a, $customer['room'], $customer['input']);

    expect(smsReplyOffer($a, $customer['room']))->not->toContain('sms')
        ->and($result)->status->toBe(OutboundStatus::Failed)->reason->toBe('no_sms_number')
        ->and(Outbound::sms())->toBe([]);
})->with(['volal z ní' => 'phone', 'psal z výlohy' => 'storefront']);

it('volal z pevné linky a jinou nemá: zpráva přes hranici a dispečer skončí failed s no_sms_number a nic neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'phone', SMS_REPLY_LANDLINE);

    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:30');

    expect($message->channel)->toBe('sms')
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('no_sms_number')
        ->and(Outbound::sms())->toBe([]);
});

it('volal z pevné linky a má i mobil: odpověď SMS odejde na mobil', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'phone', SMS_REPLY_LANDLINE);
    People::run($a, new AddPersonIdentifier($customer['person'], 'phone', SMS_REPLY_SECOND));

    expect(Rooms::message($a, $customer['input'])->sender_identifier_id)->toBe(smsReplyIdentifier($a, SMS_REPLY_LANDLINE))
        ->and(smsReplyOffer($a, $customer['room']))->toContain('sms')
        ->and(smsReplyTransport($a, $customer['room'], $customer['input'])->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(Outbound::sms(), 'phone'))->toBe([SMS_REPLY_SECOND]);
});

it('zahájená zpráva bez odpovědi jde na nejstarší číslo, na které jde SMS, ne na starší pevnou linku', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'storefront', SMS_REPLY_LANDLINE);
    People::run($a, new AddPersonIdentifier($customer['person'], 'phone', SMS_REPLY_SECOND));
    People::run($a, new AddPersonIdentifier($customer['person'], 'phone', SMS_REPLY_FIRST));

    expect(smsReplyTransport($a, $customer['room'], null)->status)->toBe(OutboundStatus::Sent)
        ->and(array_column(Outbound::sms(), 'phone'))->toBe([SMS_REPLY_SECOND]);
});

it('zpráva z výlohy identifikátor nemá', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'storefront', SMS_REPLY_FIRST);

    expect(Rooms::message($a, $customer['input'])->sender_identifier_id)->toBeNull();
});

it('po sloučení lidí jde odpověď dál na číslo, ze kterého sloučený psal: identifikátor se přesune s ním', function () {
    $a = Companies::create('Hájek podlahy');
    $into = People::create($a, 'Jan Novák', SMS_REPLY_FIRST);
    $received = Rooms::sms($a, SMS_REPLY_SECOND);
    People::merge($a, (string) $received->senderPersonId, $into);

    expect(smsReplyDispatch($a, (string) $received->roomId, (string) $received->messageId))->toBe([SMS_REPLY_SECOND]);
});

it('identifikátor jiného člověka než autora se u zprávy neuloží', function () {
    $a = Companies::create('Hájek podlahy');
    $jan = People::create($a, 'Jan Novák', SMS_REPLY_FIRST);
    People::create($a, 'Petr Dvořák', SMS_REPLY_SECOND);

    $result = People::run($a, new ReceiveMessage('sms', 'telnyx', 'msg-1', 'text', authorPersonId: $jan, senderIdentifierId: smsReplyIdentifier($a, SMS_REPLY_SECOND)));

    expect(Rooms::message($a, (string) $result->data['message_id'])->sender_identifier_id)->toBeNull();
});

it('skryté číslo identifikátor nemá', function () {
    $a = Companies::create('Hájek podlahy');

    $received = Rooms::receive($a, new IncomingMessage('sms', 'telnyx', (string) Str::uuid7(), 'Ozvěte se.'));

    expect(Rooms::message($a, (string) $received->messageId)->sender_identifier_id)->toBeNull();
});
