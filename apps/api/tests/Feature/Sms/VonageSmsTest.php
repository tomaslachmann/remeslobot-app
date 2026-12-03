<?php

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Sms\SmsTransport;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Sms\Drivers\Vonage\VonageSmsSender;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsResult;
use App\Domain\Sms\SmsSender;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Support\Tenancy\CompanyContext;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Odeslání SMS přes Vonage Messages API (#243): ovladač nad nahranými odpověďmi (`Http::fake`) a zpráva
 * místnosti přes dispečer. Skutečné API se nevolá; klíč aplikace je vlastní, vygenerovaný pro test.
 */

const VONAGE_SMS_APPLICATION = '7a3c1b52-0f4e-4d8a-9c61-2b5e8f0d4a17';
const VONAGE_SMS_ASSISTANT = '+420296111222';
const VONAGE_SMS_CUSTOMER = '+420731000111';

/** @return array{private: string, public: string} vlastní klíč RSA pro testy, jeden na proces */
function vonageSmsKey(): array
{
    static $key = null;
    if ($key === null) {
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($pair !== false);
        openssl_pkey_export($pair, $private);
        $details = openssl_pkey_get_details($pair);
        assert(is_string($private) && is_array($details));
        $key = ['private' => $private, 'public' => $details['key']];
    }

    return $key;
}

/** Vonage jako ovladač SMS s číslem parťáka firmy `$companyId`. */
function vonageSmsConfigure(?string $companyId = null): void
{
    config([
        'sms.driver' => 'vonage',
        'vonage.application_id' => VONAGE_SMS_APPLICATION,
        'vonage.private_key' => base64_encode(vonageSmsKey()['private']),
        'vonage.api_url' => 'https://api-eu.vonage.test',
        'vonage.assistant_number' => ['number' => VONAGE_SMS_ASSISTANT, 'company_id' => $companyId ?? (string) Str::uuid()],
    ]);
    app()->forgetInstance(SmsSender::class);
}

/** Odpověď Vonage na přijatou zprávu (202 s `message_uuid`), jak ji ověřil #17. */
function vonageSmsAccepted(string $uuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'): void
{
    Http::fake(['api-eu.vonage.test/v1/messages' => Http::response(['message_uuid' => $uuid], 202)]);
}

/** Chybová odpověď ve tvaru RFC 7807, jak ji Vonage vrací. */
function vonageSmsProblem(int $status): void
{
    Http::fake(['api-eu.vonage.test/v1/messages' => Http::response([
        'type' => 'https://developer.vonage.com/api-errors#problem',
        'title' => 'Problem',
        'detail' => 'The value of `to` 420731000111 is invalid.',
    ], $status, ['Content-Type' => 'application/problem+json'])]);
}

function vonageSmsSend(string $text = 'Dobrý den, přijedu zítra v 9:00.', ?string $reference = 'room-message:1'): SmsResult
{
    return app(SmsSender::class)->send(new SmsMessage(VONAGE_SMS_ASSISTANT, VONAGE_SMS_CUSTOMER, $text, $reference));
}

/** @return ArrayObject<int, string> vše, co od teď půjde do logu: zprávy i kontext */
function vonageSmsLogged(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });

    return $logged;
}

beforeEach(function () {
    vonageSmsConfigure();
});
afterEach(fn () => Outbound::resetClock());

it('202 s message_uuid: přijato s ID Vonage; tělo podle Messages API, JWT aplikace RS256 s krátkou platností', function () {
    vonageSmsAccepted('5b9d1c0e-7a2f-4e3b-8c4d-1f6a2e9b0c3d');

    $result = vonageSmsSend('Dobrý den, přijedu zítra v 9:00.', 'msg-id:2');

    expect($result)->provider->toBe('vonage')->providerMessageId->toBe('5b9d1c0e-7a2f-4e3b-8c4d-1f6a2e9b0c3d')->reason->toBeNull();
    Http::assertSent(function (Request $request) {
        $token = Str::after($request->header('Authorization')[0], 'Bearer ');
        $claims = (array) JWT::decode($token, new Key(vonageSmsKey()['public'], 'RS256'));

        return $request->method() === 'POST'
            && $request->url() === 'https://api-eu.vonage.test/v1/messages'
            && $request->data() === [
                'message_type' => 'text',
                'channel' => 'sms',
                'to' => '420731000111',
                'from' => '420296111222',
                'text' => 'Dobrý den, přijedu zítra v 9:00.',
                'client_ref' => 'msg-id:2',
            ]
            && $claims['application_id'] === VONAGE_SMS_APPLICATION
            && $claims['exp'] - $claims['iat'] === 60
            && Str::isUuid($claims['jti']);
    });
});

it('chyba 4xx: odmítnuto s kódem důvodu, v logu jen stav a typ chyby, ne číslo, text ani klíč', function (int $status, string $reason) {
    vonageSmsProblem($status);
    $logged = vonageSmsLogged();

    $result = vonageSmsSend('Tajný kód 123456');

    expect($result)->providerMessageId->toBeNull()->reason->toBe($reason)
        ->and(implode("\n", $logged->getArrayCopy()))->toContain((string) $status)
        ->not->toContain('731000111')->not->toContain('123456')->not->toContain('Bearer')
        ->not->toContain(base64_encode(vonageSmsKey()['private']));
    Http::assertSentCount(1);
})->with([
    'neplatný požadavek' => [400, 'provider_bad_request'],
    'neautorizováno' => [401, 'provider_unauthorized'],
    'kredit' => [402, 'provider_payment_required'],
    'zakázáno' => [403, 'provider_forbidden'],
    'neplatná zpráva' => [422, 'provider_invalid_message'],
    'jiná 4xx' => [409, 'provider_rejected'],
]);

it('429, 5xx a 2xx bez message_uuid: neví se, nic se neposílá znovu', function (int $status) {
    vonageSmsProblem($status);

    $result = vonageSmsSend();

    expect($result)->providerMessageId->toBeNull()->reason->toBeNull();
    Http::assertSentCount(1);
})->with(['přetížení' => 429, 'chyba serveru' => 500, 'nedostupný' => 503, 'bez ID' => 200]);

it('timeout nebo pád spojení: neví se, bez výjimky a bez čísla či textu v logu', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));
    $logged = vonageSmsLogged();

    $result = vonageSmsSend('Tajný kód 123456');

    expect($result)->providerMessageId->toBeNull()->reason->toBeNull()
        ->and(implode("\n", $logged->getArrayCopy()))->not->toContain('731000111')->not->toContain('123456');
});

it('bez ID aplikace nebo s neplatným klíčem nic neodejde: odmítnuto, nedoručuje a hodnota klíče není v logu', function (array $config) {
    config($config);
    Http::fake();
    $logged = vonageSmsLogged();

    $result = vonageSmsSend();

    expect($result)->reason->toBe(VonageSmsSender::NOT_CONFIGURED)
        ->and(app(SmsSender::class)->delivers())->toBeFalse()
        ->and(implode("\n", $logged->getArrayCopy()))->toContain('VONAGE_')->not->toContain('nejde-o-klic');
    Http::assertNothingSent();
})->with([
    'bez ID aplikace' => [['vonage.application_id' => null]],
    'bez klíče' => [['vonage.private_key' => '']],
    'klíč není PEM' => [['vonage.private_key' => base64_encode('nejde-o-klic')]],
]);

it('kód pro přihlášení jde stejným ovladačem s textovým odesílatelem z konfigurace, ne z čísla parťáka', function () {
    $default = config('sms.code_sender');
    config(['sms.code_sender' => 'TestOdesil']);
    vonageSmsAccepted();

    app(PhoneCodes::class)->send('+420777999888', new SignInOrigin('203.0.113.1'));

    Http::assertSent(fn (Request $request) => $request['from'] === 'TestOdesil' && $request['to'] === '420777999888'
        && ! isset($request['client_ref']));
    expect($default)->toBe('Remeslobot');
});

it('Vonage bez klíče SMS v místnosti nenabídne: zpráva by jen skončila jako neodeslaná', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure($a->id);
    config(['vonage.private_key' => '']);
    $customer = Outbound::customer($a, 'sms');

    $offer = CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer($customer['room']));

    expect($offer->channels)->not->toContain('sms');
});

it('zpráva místnosti odejde přes Vonage z čísla parťáka firmy: uloží se provider vonage a message_uuid', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure($a->id);
    vonageSmsAccepted('5b9d1c0e-7a2f-4e3b-8c4d-1f6a2e9b0c3d');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)
        ->provider->toBe('vonage')->provider_message_id->toBe('5b9d1c0e-7a2f-4e3b-8c4d-1f6a2e9b0c3d');
    Http::assertSent(fn (Request $request) => $request['from'] === '420296111222' && $request['to'] === '420731000111'
        && $request['client_ref'] === "{$message->id}:1");
});

it('timeout zprávy místnosti: stav neznámé, nic se znovu nepošle a po dohledání bez výsledku přijde „Poslat znovu?“', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure($a->id);
    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        $attempts++;

        throw new ConnectionException('cURL error 28: Operation timed out');
    });
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');

    Outbound::dispatch('2026-11-03 10:01');
    $unknown = Outbound::message($a, $message->id)->status;
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 1));
    }

    expect($unknown)->toBe(OutboundStatus::Unknown)
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown)
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(Outbound::proposals($a)[0]->payload['command']['type'] ?? null)->toBe('resend_message')
        ->and($attempts)->toBe(1);
});

it('zprávu místnosti Vonage odmítne (4xx): stav selhalo s kódem důvodu', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure($a->id);
    vonageSmsProblem(422);
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');

    Outbound::dispatch('2026-11-03 10:01');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('provider_invalid_message');
    Http::assertSentCount(1);
});

it('firma bez čísla parťáka: SMS se nenabídne a zpráva neodejde', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure();
    Http::fake();
    $customer = Outbound::customer($a, 'sms');

    $offer = CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer($customer['room']));
    $result = app(SmsTransport::class)->send(new OutgoingMessage($a->id, (string) Str::uuid7(), $customer['room'], $customer['person'], 'Dobrý den', 'x:1'));

    expect($offer->channels)->not->toContain('sms')
        ->and($result)->status->toBe(OutboundStatus::Failed)->reason->toBe('no_sender_number');
    Http::assertNothingSent();
});

it('zpráva na číslo parťáka samotného neodejde (ochrana proti smyčce)', function () {
    $a = Companies::create('Hájek podlahy');
    vonageSmsConfigure($a->id);
    Http::fake();
    $customer = Outbound::customer($a, 'sms', VONAGE_SMS_ASSISTANT);

    $offer = CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer($customer['room']));
    $result = app(SmsTransport::class)->send(new OutgoingMessage($a->id, (string) Str::uuid7(), $customer['room'], $customer['person'], 'Dobrý den', 'x:1'));

    expect($offer->channels)->not->toContain('sms')
        ->and($result)->status->toBe(OutboundStatus::Failed)->reason->toBe('own_number');
    Http::assertNothingSent();
});
