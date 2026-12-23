<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Ses\SesEmailSender;
use App\Domain\Email\EmailAttachment;
use App\Domain\Email\EmailImage;
use App\Domain\Email\EmailMessage;
use App\Domain\Email\Ses\Status\SesEvent;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use AsyncAws\Core\AbstractApi;
use AsyncAws\Core\Credentials\ConfigurationProvider;
use AsyncAws\Ses\SesClient;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Ovladač e-mailu Amazon SES (#2005): SESv2 SendEmail nad falešným HTTP klientem (`MockHttpClient`), skutečné AWS se
 * nevolá a klíče jsou smyšlené. Ovladač přímo i zpráva místnosti přes dispečer (šev 1).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | SES přijme (200 s MessageId) | `sent`, poskytovatel `ses`, ID zprávy SES; tělo s konfigurační sadou, štítky `SesEvent::tags()` a předmětem |
 * | e-mail s přílohou (#2036) | `Simple.Attachments`: obsah v base64, jméno, typ, příloha (ne vložená); bez přílohy pole chybí |
 * | e-mail s přílohou odmítnutý 4xx | táž zpráva jednou znovu bez přílohy, varování v logu; 5xx a 429 nic znovu |
 * | obrázek v těle (#1595) | tělo HTML vedle textu, obrázek jako vložená příloha (`INLINE`, `ContentId`); odmítnutá zpráva odejde znovu jen jako text |
 * | odmítnutí 4xx | `failed` s kódem důvodu podle kódu chyby SES, jinak podle stavu |
 * | 429, 5xx, 200 bez MessageId | `unknown`, jeden požadavek, nic znovu |
 * | výpadek spojení nebo časový strop (i během těla odpovědi 200), tělo 200 není JSON | `unknown`, bez výjimky |
 * | log | stav a kód chyby, ne adresa, text ani klíč |
 * | chybí klíč, tajemství, konfigurační sada nebo odesílatel | nedoručuje, e-mail se nenabídne |
 * | zpráva místnosti přes dispečer | `sent` s ID zprávy SES, z adresy odesílatele z konfigurace, s neutrálním předmětem |
 */

uses(CleanDatabase::class);

const SES_SENDER_FROM = 'bara@remeslobot.test';

const SES_SENDER_TO = 'jana.novakova@example.cz';

/** SES jako ovladač e-mailu se smyšlenými údaji; klient nad falešným HTTP `$http`. */
function sesSenderConfigure(MockHttpClient $http): void
{
    config([
        'email.driver' => 'ses',
        'email.ses.region' => 'eu-central-1',
        'email.ses.key' => 'AKIATESTKEY000000000',
        'email.ses.secret' => 'smysleny-tajny-klic',
        'email.ses.configuration_set' => 'remeslobot-events',
        'email.ses.from' => SES_SENDER_FROM,
    ]);
    app()->instance(SesClient::class, SesEmailSender::client($http));
    app()->forgetInstance(EmailDriver::class);
}

/**
 * Falešné HTTP, které na každý požadavek vrátí další odpověď a zapíše si ho.
 *
 * @param  list<MockResponse>  $responses
 * @param  ArrayObject<int, array{method: string, url: string, body: array<mixed>}>  $requests
 */
function sesSenderHttp(array $responses, ArrayObject $requests): MockHttpClient
{
    return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses, $requests): MockResponse {
        $requests[] = ['method' => $method, 'url' => $url, 'body' => json_decode((string) ($options['body'] ?? '{}'), true)];

        return array_shift($responses) ?? throw new LogicException('Další požadavek na SES, se kterým test nepočítá.');
    });
}

/** Chybová odpověď SES (JSON REST) se stavem `$status` a kódem chyby `$code`. */
function sesSenderError(int $status, ?string $code): MockResponse
{
    $headers = $code === null ? [] : ['x-amzn-ErrorType' => $code];

    return new JsonMockResponse(['message' => 'Email address is not verified: '.SES_SENDER_TO], ['http_code' => $status, 'response_headers' => $headers]);
}

function sesSenderSend(string $text = 'Tajný text zprávy'): DispatchResult
{
    return app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Nová zpráva', $text, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2'));
}

/** @return ArrayObject<int, string> vše, co od teď půjde do logu: zprávy i kontext */
function sesSenderLogged(): ArrayObject
{
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
        $logged[] = $event->message.' '.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });

    return $logged;
}

afterEach(fn () => Outbound::resetClock());

it('SES přijme: odesláno s ID zprávy SES; SESv2 SendEmail s konfigurační sadou, štítky a předmětem', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));
    $company = (string) Str::uuid7();

    $result = app(SesEmailSender::class)->send(new EmailMessage($company, SES_SENDER_FROM, SES_SENDER_TO, 'Nová zpráva', "Dobrý den,\nv sobotu v 8.", 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2'));

    expect($result)->status->toBe(OutboundStatus::Sent)->provider->toBe(SesEvent::PROVIDER)->providerMessageId->toBe('0107019abc-ses')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['method'])->toBe('POST')
        ->and($requests[0]['url'])->toBe('https://email.eu-central-1.amazonaws.com/v2/email/outbound-emails')
        ->and($requests[0]['body'])->toBe([
            'FromEmailAddress' => SES_SENDER_FROM,
            'Destination' => ['ToAddresses' => [SES_SENDER_TO]],
            'Content' => ['Simple' => [
                'Subject' => ['Data' => 'Nová zpráva', 'Charset' => 'UTF-8'],
                'Body' => ['Text' => ['Data' => "Dobrý den,\nv sobotu v 8.", 'Charset' => 'UTF-8']],
            ]],
            'EmailTags' => array_map(fn (string $name, string $value) => ['Name' => $name, 'Value' => $value], array_keys($tags = SesEvent::tags($company, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2')), array_values($tags)),
            'ConfigurationSetName' => 'remeslobot-events',
        ]);
});

it('příloha (#2036): v jednoduché zprávě jako `Attachments` s obsahem v base64, jménem a typem', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));
    $pdf = new EmailAttachment('Nabídka – Koupelna Nováková.pdf', 'application/pdf', "%PDF-1.7\n\x00\xFF");

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Nabídka', 'Text', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', [$pdf]));

    expect($result)->status->toBe(OutboundStatus::Sent)
        ->and($requests[0]['body']['Content']['Simple']['Attachments'])->toBe([[
            'RawContent' => base64_encode("%PDF-1.7\n\x00\xFF"),
            'ContentDisposition' => 'ATTACHMENT',
            'FileName' => 'Nabídka – Koupelna Nováková.pdf',
            'ContentTransferEncoding' => 'BASE64',
            'ContentType' => 'application/pdf',
        ]]);
});

it('obrázek v těle (#1595): tělo HTML vedle textu a obrázek jako vložená příloha s ContentId', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));
    $qr = new EmailImage('invoice_issued', 'QR platba.png', "\x89PNG\x00\xFF", 'QR platba');

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Faktura 2026000001', "Posílám fakturu.\nOdkaz", 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', [], [$qr]));

    expect($result)->status->toBe(OutboundStatus::Sent)
        ->and($requests[0]['body']['Content']['Simple']['Body'])->toEqual([
            'Text' => ['Data' => "Posílám fakturu.\nOdkaz", 'Charset' => 'UTF-8'],
            'Html' => ['Data' => "<p>Posílám fakturu.<br>\nOdkaz</p><p><img src=\"cid:invoice_issued\" alt=\"QR platba\" width=\"220\"></p>", 'Charset' => 'UTF-8'],
        ])
        ->and($requests[0]['body']['Content']['Simple']['Attachments'])->toEqual([[
            'RawContent' => base64_encode("\x89PNG\x00\xFF"),
            'ContentDisposition' => 'INLINE',
            'FileName' => 'QR platba.png',
            'ContentId' => 'invoice_issued',
            'ContentTransferEncoding' => 'BASE64',
            'ContentType' => 'image/png',
        ]]);
});

it('SES odmítne e-mail s obrázkem (4xx): táž zpráva odejde jednou znovu jen jako text', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([sesSenderError(400, 'BadRequestException'), new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));
    $qr = new EmailImage('invoice_issued', 'QR platba.png', 'png', 'QR platba');

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Faktura', 'Text s odkazem', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', [], [$qr]));

    expect($result)->status->toBe(OutboundStatus::Sent)->providerMessageId->toBe('0107019abc-ses')
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]['body']['Content']['Simple']['Body'])->toHaveKey('Html')
        ->and($requests[1]['body']['Content']['Simple'])->not->toHaveKey('Attachments')
        ->and($requests[1]['body']['Content']['Simple']['Body'])->toBe(['Text' => ['Data' => 'Text s odkazem', 'Charset' => 'UTF-8']]);
});

it('odpověď do vlákna (#242): Reply-To a hlavičky vlákna jdou v požadavku; e-mail bez nich je nemá', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => '0107019abc-ses']), new JsonMockResponse(['MessageId' => '0107019abd-ses'])], $requests));
    $headers = ['In-Reply-To' => '<a1@posta.example>', 'References' => '<r1@posta.example> <a1@posta.example>'];

    app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Re: Kapající baterie', 'Text', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', replyTo: 'hajek@posta.example', headers: $headers));
    app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Nová zpráva', 'Text', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:3'));

    expect($requests[0]['body']['ReplyToAddresses'])->toBe(['hajek@posta.example'])
        ->and($requests[0]['body']['Content']['Simple']['Headers'])->toBe([
            ['Name' => 'In-Reply-To', 'Value' => '<a1@posta.example>'],
            ['Name' => 'References', 'Value' => '<r1@posta.example> <a1@posta.example>'],
        ])
        ->and($requests[1]['body'])->not->toHaveKey('ReplyToAddresses')
        ->and($requests[1]['body']['Content']['Simple'])->not->toHaveKey('Headers');
});

it('SES odmítne e-mail s hlavičkami vlákna (4xx): táž zpráva odejde jednou znovu bez nich, Reply-To zůstane', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([sesSenderError(400, 'BadRequestException'), new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Re: Kapající baterie', 'Text', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', replyTo: 'hajek@posta.example', headers: ['In-Reply-To' => '<a1@posta.example>']));

    expect($result)->status->toBe(OutboundStatus::Sent)
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]['body']['Content']['Simple'])->toHaveKey('Headers')
        ->and($requests[1]['body']['Content']['Simple'])->not->toHaveKey('Headers')
        ->and($requests[1]['body']['ReplyToAddresses'])->toBe(['hajek@posta.example'])
        ->and($requests[1]['body']['Content']['Simple']['Subject']['Data'])->toBe('Re: Kapající baterie');
});

it('SES odmítne e-mail s přílohou (4xx): táž zpráva odejde jednou znovu bez přílohy, v logu varování', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([sesSenderError(400, 'BadRequestException'), new JsonMockResponse(['MessageId' => '0107019abc-ses'])], $requests));
    $logged = sesSenderLogged();
    $pdf = new EmailAttachment('Nabídka – Koupelna Nováková.pdf', 'application/pdf', '%PDF-1.7');

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Nabídka', 'Text s odkazem', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', [$pdf]));

    expect($result)->status->toBe(OutboundStatus::Sent)->providerMessageId->toBe('0107019abc-ses')
        ->and($requests)->toHaveCount(2)
        ->and($requests[0]['body']['Content']['Simple'])->toHaveKey('Attachments')
        ->and($requests[1]['body']['Content']['Simple'])->not->toHaveKey('Attachments')
        ->and($requests[1]['body']['Content']['Simple']['Body']['Text']['Data'])->toBe('Text s odkazem')
        ->and(implode("\n", $logged->getArrayCopy()))->toContain('odchází znovu jen jako text');
});

it('e-mail s přílohou, výsledek se neví (5xx, 429): znovu se nic neposílá', function (int $status) {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([sesSenderError($status, null)], $requests));
    $pdf = new EmailAttachment('Nabídka.pdf', 'application/pdf', '%PDF-1.7');

    $result = app(SesEmailSender::class)->send(new EmailMessage((string) Str::uuid7(), SES_SENDER_FROM, SES_SENDER_TO, 'Nabídka', 'Text', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:2', [$pdf]));

    expect($result)->status->toBe(OutboundStatus::Unknown)->and($requests)->toHaveCount(1);
})->with([500, 429]);

it('odmítnutí 4xx: nedoručeno s kódem důvodu; v logu stav a kód chyby, ne adresa, text ani klíč', function (int $status, ?string $code, string $reason) {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([sesSenderError($status, $code)], $requests));
    $logged = sesSenderLogged();

    $result = sesSenderSend('Tajný text zprávy');

    expect($result)->status->toBe(OutboundStatus::Failed)->reason->toBe($reason)->providerMessageId->toBeNull()
        ->and($requests)->toHaveCount(1)
        ->and($log = implode("\n", $logged->getArrayCopy()))->toContain((string) $status)
        ->not->toContain(SES_SENDER_TO)->not->toContain('Tajný text')->not->toContain('smysleny-tajny-klic');
    if ($code !== null) {
        expect($log)->toContain($code);
    }
})->with([
    'zpráva odmítnuta' => [400, 'MessageRejected', 'email_message_rejected'],
    'neověřená doména' => [400, 'MailFromDomainNotVerifiedException', 'email_sender_not_verified'],
    'pozastavený účet' => [400, 'AccountSuspendedException', 'provider_account_suspended'],
    'pozastavené odesílání' => [400, 'SendingPausedException', 'provider_sending_paused'],
    'denní strop' => [400, 'LimitExceededException', 'provider_limit_exceeded'],
    'neplatný požadavek' => [400, 'BadRequestException', 'provider_bad_request'],
    'chybí konfigurační sada' => [404, 'NotFoundException', 'provider_not_found'],
    'neplatný podpis' => [403, 'InvalidSignatureException', 'provider_forbidden'],
    'jiná 4xx bez kódu' => [409, null, 'provider_rejected'],
]);

it('429, 5xx a odpověď bez MessageId: neví se, nic se neposílá znovu a v logu není adresa ani text', function (MockResponse $response) {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([$response, new JsonMockResponse(['MessageId' => 'druhy-pokus'])], $requests));
    $logged = sesSenderLogged();

    $result = sesSenderSend('Tajný text zprávy');

    expect($result)->status->toBe(OutboundStatus::Unknown)->providerMessageId->toBeNull()->reason->toBeNull()
        ->and($requests)->toHaveCount(1)
        ->and(implode("\n", $logged->getArrayCopy()))->not->toContain(SES_SENDER_TO)->not->toContain('Tajný text')->not->toContain('smysleny-tajny-klic');
})->with([
    'přetížení' => fn () => sesSenderError(429, 'TooManyRequestsException'),
    'chyba serveru' => fn () => sesSenderError(500, 'InternalFailure'),
    'nedostupný' => fn () => sesSenderError(503, null),
    'bez ID' => fn () => new JsonMockResponse([]),
]);

it('odpověď 200, jejíž tělo se nedočte nebo není JSON: neví se, bez výjimky, nic znovu a v logu není adresa ani text', function (MockResponse $response) {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([$response, new JsonMockResponse(['MessageId' => 'druhy-pokus'])], $requests));
    $logged = sesSenderLogged();

    $result = sesSenderSend('Tajný text zprávy');

    expect($result)->status->toBe(OutboundStatus::Unknown)->providerMessageId->toBeNull()
        ->and($requests)->toHaveCount(1)
        ->and(implode("\n", $logged->getArrayCopy()))->not->toContain(SES_SENDER_TO)->not->toContain('Tajný text');
})->with([
    'spojení spadne během těla' => fn () => new MockResponse(['{"MessageId": "0107', new TransportException('Connection reset by peer')], ['http_code' => 200]),
    'tělo není JSON' => fn () => new MockResponse('<html>Gateway</html>', ['http_code' => 200]),
]);

it('výpadek spojení nebo časový strop: neví se, bez výjimky a bez adresy či textu v logu', function () {
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new MockResponse('', ['error' => 'Idle timeout reached for "https://email.eu-central-1.amazonaws.com".'])], $requests));
    $logged = sesSenderLogged();

    $result = sesSenderSend('Tajný text zprávy');

    expect($result)->status->toBe(OutboundStatus::Unknown)
        ->and(implode("\n", $logged->getArrayCopy()))->not->toContain(SES_SENDER_TO)->not->toContain('Tajný text');
});

it('klient SES bere adresu API a přístupové údaje jen z konfigurace, proměnné AWS_* ignoruje a neopakuje požadavky', function () {
    $requests = new ArrayObject;
    putenv('AWS_ENDPOINT_URL=https://jinam.example.test');
    putenv('AWS_ROLE_ARN=arn:aws:iam::123456789012:role/cizi');
    try {
        sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => 'id'])], $requests));
        $result = sesSenderSend();
    } finally {
        putenv('AWS_ENDPOINT_URL');
        putenv('AWS_ROLE_ARN');
    }
    $client = SesEmailSender::client();

    expect($result->status)->toBe(OutboundStatus::Sent)
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['url'])->toBe('https://email.eu-central-1.amazonaws.com/v2/email/outbound-emails')
        ->and(Closure::bind(fn () => $this->credentialProvider, $client, AbstractApi::class)())->toBeInstanceOf(ConfigurationProvider::class)
        ->and(Closure::bind(fn () => $this->httpClient, $client, AbstractApi::class)())->not->toBeInstanceOf(RetryableHttpClient::class);
});

it('produkční klient SES má časové stropy z konfigurace (nečeká donekonečna)', function () {
    config(['email.ses.timeout' => 5.0, 'email.ses.max_duration' => 15.0]);
    $http = Closure::bind(fn () => $this->httpClient, SesEmailSender::client(), AbstractApi::class)();
    $options = (new ReflectionProperty($http, 'defaultOptions'))->getValue($http);

    expect($options)->toHaveKey('timeout', 5.0)->toHaveKey('max_duration', 15.0);
});

it('bez kteréhokoli údaje SES nedoručuje a e-mail v místnosti nenabídne', function (string $setting) {
    $a = Companies::create('Hájek podlahy');
    sesSenderConfigure(sesSenderHttp([], new ArrayObject));
    config(["email.ses.{$setting}" => '']);
    $received = Rooms::receive($a, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: SES_SENDER_TO));

    expect(app(SesEmailSender::class)->delivers())->toBeFalse()
        ->and(CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer((string) $received->roomId))->channels)->not->toContain('email');
})->with(['region', 'key', 'secret', 'configuration_set', 'from']);

it('zpráva místnosti přes dispečer: odejde přes SES z adresy z konfigurace s předmětem bez modelu (název firmy) a ID zprávy SES', function () {
    Outbound::at('2026-11-03 10:00');
    $a = Companies::create('Hájek podlahy');
    $requests = new ArrayObject;
    sesSenderConfigure(sesSenderHttp([new JsonMockResponse(['MessageId' => '0107019room-ses'])], $requests));
    $received = Rooms::receive($a, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kolik stojí podlaha?', senderAddress: SES_SENDER_TO));

    $message = Outbound::queued($a, Outbound::send($a, (string) $received->roomId, new HandoffTemplate, InitiatedBy::Handoff, (string) $received->messageId));
    Outbound::dispatch('2026-11-03 10:30');
    $sent = Outbound::message($a, $message->id);

    expect($sent)->status->toBe(OutboundStatus::Sent)->provider->toBe('ses')->provider_message_id->toBe('0107019room-ses')
        ->and($requests)->toHaveCount(1)
        ->and($requests[0]['body'])->FromEmailAddress->toBe(SES_SENDER_FROM)
        ->and($requests[0]['body']['Destination'])->toBe(['ToAddresses' => [SES_SENDER_TO]])
        ->and($requests[0]['body']['Content']['Simple']['Subject']['Data'])->toBe('Hájek podlahy')
        ->and($requests[0]['body']['EmailTags'])->toBe([
            ['Name' => SesEvent::TAG_COMPANY, 'Value' => $a->id],
            ['Name' => SesEvent::TAG_MESSAGE, 'Value' => $message->id],
            ['Name' => SesEvent::TAG_ATTEMPT, 'Value' => '1'],
        ]);
});
