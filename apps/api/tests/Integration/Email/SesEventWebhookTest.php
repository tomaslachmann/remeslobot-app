<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Email\Ses\Status\SesEvent;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Events\PersonIdentifierComplained;
use App\Domain\People\Identifiers\IdentifierFingerprint;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;

/*
 * Události e-mailu z Amazon SES přes SNS (#1594): tvar událostí podle dokumentace publikování událostí SES, obálka SNS
 * podepsaná vlastním vygenerovaným klíčem a certifikátem, který „stáhne“ falešný HTTP klient. E-mail odchází testovacím
 * odesláním kanálu `email` (skutečné přinese #244), takže se SES ani SNS nevolá. Integration s čistou databází jako
 * doručenky SMS (#1034): dispečer odesílá mimo transakci testu.
 */

uses(CleanDatabase::class);

const SES_TOPIC = 'arn:aws:sns:eu-central-1:123456789012:remeslobot-ses-events';
const SES_CERT_URL = 'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-0000000000000000000000.pem';
const SES_SUBSCRIBE_URL = 'https://sns.eu-central-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=x&Token=abc';
const SES_ADDRESS = 'jan.novak@example.cz';
/** Adresy certifikátu, které kontrola adresy nepustí, i když by z nich certifikát šel stáhnout. */
const SES_FORGED_CERT_URLS = [
    'https://sns.eu-central-1.amazonaws.com.evil.example/cert.pem',
    'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0000000000000000000000.pem',
    'https://sns.eu-central-1.amazonaws.com:8443/SimpleNotificationService-0000000000000000000000.pem',
    'https://x@sns.eu-central-1.amazonaws.com/SimpleNotificationService-0000000000000000000000.pem',
    'https://sns.eu-central-1.amazonaws.com/jinde/cert.pem',
    'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-0000000000000000000000.pem?x=1',
];

beforeEach(function () {
    Outbound::registerTestModules();
    config(['services.ses.events_topic_arn' => SES_TOPIC]);
    Http::fake([SES_CERT_URL => Http::response(sesKeys()['certificate']), 'https://sns.eu-central-1.amazonaws.com/?Action=*' => Http::response('<ConfirmSubscriptionResponse/>')]);
    $this->company = Companies::create('Hájek podlahy');
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message->message.' '.json_encode($message->context, JSON_UNESCAPED_UNICODE);
    });
});
afterEach(fn () => Outbound::resetClock());

/** Klíč a certifikát „SNS“ pro celý soubor (vygenerovat RSA klíč stojí čas). */
function sesKeys(): array
{
    static $keys = null;
    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $certificate);
        $keys = ['key' => $key, 'certificate' => $certificate];
    }

    return $keys;
}

/** Zpráva parťáka e-mailem, odeslaná jedním během plánovače (stav `sent`). */
function sesDispatched(Company $company): RoomMessage
{
    Outbound::at('2026-12-04 10:00');
    $message = Outbound::initiated($company, 'email');
    Outbound::dispatch('2026-12-04 10:01');

    return Outbound::message($company, $message->id);
}

/**
 * Událost SES ke zprávě `$message` se štítky, které jí dá odeslání (firma lze podvrhnout).
 *
 * @param  array<string, mixed>  $extra
 */
function sesEvent(string $type, RoomMessage $message, array $extra = [], ?string $company = null): array
{
    $tags = array_map(fn (string $value) => [$value], SesEvent::tags($company ?? $message->company_id, Addressee::reference($message->id, $message->attempt)));

    return [
        'eventType' => $type,
        'mail' => ['timestamp' => '2026-12-04T09:01:05.000Z', 'messageId' => '0107019'.Str::random(10), 'source' => 'bara@remeslobot.cz', 'destination' => [SES_ADDRESS], 'tags' => ['ses:configuration-set' => ['remeslobot'], ...$tags]],
        ...$extra,
    ];
}

/** @return array<string, mixed> */
function sesBounce(string $bounceType): array
{
    return ['bounce' => ['bounceType' => $bounceType, 'bounceSubType' => 'General', 'bouncedRecipients' => [['emailAddress' => SES_ADDRESS]], 'timestamp' => '2026-12-04T09:01:06.000Z', 'feedbackId' => 'f-1']];
}

/** @return array<string, mixed> */
function sesComplaint(string $address = SES_ADDRESS): array
{
    return ['complaint' => ['complainedRecipients' => [['emailAddress' => $address]], 'timestamp' => '2026-12-04T09:05:00.000Z', 'feedbackId' => 'f-2', 'complaintFeedbackType' => 'abuse']];
}

/**
 * Podepsaná obálka SNS; `$override` přepíše pole až po podpisu (podvržení).
 *
 * @param  array<string, mixed>  $fields
 * @param  array<string, mixed>  $override
 */
function sesEnvelope(string $type, array $fields, string $topic = SES_TOPIC, array $override = [], string $version = '2'): array
{
    $message = ['Type' => $type, 'MessageId' => (string) Str::uuid(), 'TopicArn' => $topic, 'Timestamp' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), ...$fields];
    $order = $type === 'Notification' ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'] : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
    $signed = implode('', array_map(fn (string $field) => isset($message[$field]) ? "{$field}\n{$message[$field]}\n" : '', $order));
    openssl_sign($signed, $signature, sesKeys()['key'], $version === '1' ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256);

    return [...$message, 'SignatureVersion' => $version, 'Signature' => base64_encode($signature), 'SigningCertURL' => SES_CERT_URL, ...$override];
}

/** Obálka oznámení s událostí `$event` a dalšími podepsanými poli `$fields`. */
function sesNotification(array $event, array $fields = [], array $override = [], string $version = '2'): array
{
    return sesEnvelope('Notification', ['Message' => (string) json_encode($event), ...$fields], override: $override, version: $version);
}

function sesPost(mixed $test, array $envelope): TestResponse
{
    return $test->call('POST', '/api/webhooks/ses/events', [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8', 'HTTP_X_AMZ_SNS_MESSAGE_TYPE' => $envelope['Type'] ?? ''], (string) json_encode($envelope));
}

function sesNotify(mixed $test, array $event, array $override = []): TestResponse
{
    return sesPost($test, sesEnvelope('Notification', ['Message' => (string) json_encode($event)], override: $override));
}

/** @return array<string, int> Všechno, co událost může zapsat. */
function sesWrites(Company $company): array
{
    return collect(['domain_events', 'action_invocations', 'assistant_steps'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

/** E-mail člověka místnosti zprávy; vrací ID identifikátoru. */
function sesEmailOf(Company $company, RoomMessage $message, string $address = SES_ADDRESS): string
{
    $person = (string) Outbound::roomPerson($company, $message->room_id);
    expect(People::run($company, new AddPersonIdentifier($person, 'email', $address))->ok())->toBeTrue();

    return CompanyActions::string(CompanyContext::run($company->id, fn () => DB::table('person_identifiers')->where('type', 'email')->where('value_normalized', $address)->value('id')), 'E-mail se nepřidal.');
}

function sesComplainedAt(Company $company, string $identifierId): mixed
{
    return CompanyContext::run($company->id, fn () => PersonIdentifier::query()->findOrFail($identifierId)->complained_at?->toIso8601String());
}

it('e-mail doručen: zpráva má stav doručeno a SNS dostane 204', function () {
    $message = sesDispatched($this->company);

    $response = sesNotify($this, sesEvent('Delivery', $message, ['delivery' => ['recipients' => [SES_ADDRESS], 'smtpResponse' => '250 OK']]));

    $response->assertNoContent();
    ApiContract::matches($response, 'POST', '/webhooks/ses/events');
    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Delivered)->provider->toBe('ses')
        ->and(collect(CompanyActions::events($this->company, 'room.message_status_changed'))->last()['payload']['status'] ?? null)->toBe('delivered');
});

it('trvalé a neurčené vrácení dá stav selhalo s kódem důvodu a podnět parťákovi; adresa není v logu ani v událostech', function (string $bounceType, string $reason) {
    $message = sesDispatched($this->company);

    sesNotify($this, sesEvent('Bounce', $message, sesBounce($bounceType)))->assertNoContent();

    $last = collect(CompanyActions::events($this->company, 'room.message_status_changed'))->last();
    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe($reason)
        ->and($last['payload'] ?? null)->toMatchArray(['status' => 'failed', 'reason' => $reason])
        ->and(implode("\n", $this->logged))->not->toContain(SES_ADDRESS)
        ->and(CompanyActions::events($this->company, ''))->toContainNoPersonalData([SES_ADDRESS]);
})->with([
    'trvalé (neexistující adresa)' => ['Permanent', 'email_bounced'],
    'neurčené' => ['Undetermined', 'email_bounce_undetermined'],
]);

it('dočasné vrácení a zdržení stav nemění, SES zkouší dál', function (string $type, array $extra) {
    $message = sesDispatched($this->company);
    $writes = sesWrites($this->company);

    sesNotify($this, sesEvent($type, $message, $extra))->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(sesWrites($this->company))->toBe($writes);
})->with([
    'dočasné vrácení' => ['Bounce', sesBounce('Transient')],
    'zdržení doručení' => ['DeliveryDelay', ['deliveryDelay' => ['delayType' => 'MailboxFull']]],
    'otevření (nezapisuje se)' => ['Open', []],
]);

it('odmítnutí od SES dá stav selhalo jako odmítnutí poskytovatelem', function () {
    $message = sesDispatched($this->company);

    sesNotify($this, sesEvent('Reject', $message, ['reject' => ['reason' => 'Bad content']]))->assertNoContent();

    expect(Outbound::message($this->company, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('provider_rejected');
});

it('opakovaný webhook nic nezmění a nezaloží druhý krok', function () {
    $message = sesDispatched($this->company);
    $envelope = sesEnvelope('Notification', ['Message' => (string) json_encode(sesEvent('Bounce', $message, sesBounce('Permanent')))]);
    sesPost($this, $envelope)->assertNoContent();
    $writes = sesWrites($this->company);

    sesPost($this, $envelope)->assertNoContent();
    expect(sesWrites($this->company))->toBe($writes);

    // Opožděná událost starší stav nezapíše: doručení po vrácení stav ani log nezmění.
    sesNotify($this, sesEvent('Delivery', $message))->assertNoContent();

    expect(sesWrites($this->company)['domain_events'])->toBe($writes['domain_events'])
        ->and(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Failed);
});

it('událost, která předběhne výsledek odeslání, vrátí 503 a SNS ji zopakuje', function () {
    Outbound::at('2026-12-04 10:00');
    $message = Outbound::initiated($this->company, 'email');

    $response = sesNotify($this, sesEvent('Delivery', $message));

    $response->assertStatus(503);
    ApiContract::matches($response, 'POST', '/webhooks/ses/events');
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Queued);
});

it('stížnost: na adresu už nic neodejde, parťák má podnět v místnosti člověka a stav zprávy se nemění', function () {
    $message = sesDispatched($this->company);
    $identifier = sesEmailOf($this->company, $message);

    sesNotify($this, sesEvent('Complaint', $message, sesComplaint(strtoupper(SES_ADDRESS))))->assertNoContent();

    $events = CompanyActions::events($this->company, 'person.identifier_complained');
    $row = CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'person.identifier_complained')->first());
    $subject = CompanyContext::run($this->company->id, fn () => app(PersonIdentifierComplained::class)->cueSubject(StoredEvent::fromRow($row, app(EventTypes::class))));
    expect(sesComplainedAt($this->company, $identifier))->not->toBeNull()
        ->and($events)->toHaveCount(1)
        ->and($events[0]['payload'])->toEqualCanonicalizing(['identifier_id' => $identifier, 'type' => 'email'])
        ->and($events[0]['aggregate_id'])->toBe(Outbound::roomPerson($this->company, $message->room_id))
        ->and($subject?->id)->toBe($message->room_id)
        ->and(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(implode("\n", $this->logged))->not->toContain(SES_ADDRESS)
        ->and(CompanyActions::events($this->company, ''))->toContainNoPersonalData([SES_ADDRESS]);
});

it('opakovaná stížnost ani stížnost s neplatnou adresou nic nezapíše', function () {
    $message = sesDispatched($this->company);
    $identifier = sesEmailOf($this->company, $message);
    sesNotify($this, sesEvent('Complaint', $message, sesComplaint()))->assertNoContent();
    $complainedAt = sesComplainedAt($this->company, $identifier);
    $writes = sesWrites($this->company);

    sesNotify($this, sesEvent('Complaint', $message, sesComplaint()))->assertNoContent();
    sesNotify($this, sesEvent('Complaint', $message, sesComplaint('není adresa')))->assertNoContent();

    expect(sesWrites($this->company))->toBe($writes)
        ->and(sesComplainedAt($this->company, $identifier))->toBe($complainedAt);
});

it('stížnost doručená až po odebrání adresy se zapíše a znovu přidaná adresa zůstane zablokovaná', function () {
    $message = sesDispatched($this->company);
    sesEmailOf($this->company, $message);
    $person = (string) Outbound::roomPerson($this->company, $message->room_id);
    expect(People::run($this->company, new RemovePersonIdentifier($person, 'email', SES_ADDRESS))->ok())->toBeTrue();

    sesNotify($this, sesEvent('Complaint', $message, sesComplaint(strtoupper(SES_ADDRESS))))->assertNoContent();
    $again = sesEmailOf($this->company, $message);

    expect(sesComplainedAt($this->company, $again))->not->toBeNull()
        ->and(People::load($this->company, $person)['person']->reachableIdentifiers()->pluck('type')->all())->toBe(['phone'])
        ->and(implode("\n", $this->logged))->not->toContain(SES_ADDRESS);
});

it('stížnosti na dvě adresy zapíše obě', function () {
    $message = sesDispatched($this->company);
    $first = sesEmailOf($this->company, $message);
    $second = sesEmailOf($this->company, $message, 'jan.prace@example.cz');

    sesNotify($this, sesEvent('Complaint', $message, sesComplaint()))->assertNoContent();
    sesNotify($this, sesEvent('Complaint', $message, sesComplaint('jan.prace@example.cz')))->assertNoContent();

    expect(sesComplainedAt($this->company, $first))->not->toBeNull()
        ->and(sesComplainedAt($this->company, $second))->not->toBeNull();
    $records = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', RecordIdentifierComplaint::class)->get());
    expect($records)->toHaveCount(2)
        ->and((string) $records->toJson())->not->toContain('example.cz')
        ->and($records->pluck('idempotency_key')->all())->not->toContain('complaint:'.hash('sha256', 'email:'.SES_ADDRESS));
});

it('stížnost zapsaná podruhé jiným klíčem nic nezapíše', function () {
    $message = sesDispatched($this->company);
    sesEmailOf($this->company, $message);
    $first = CompanyActions::run($this->company, new RecordIdentifierComplaint(IdentifierFingerprint::of($this->company->id, 'email', SES_ADDRESS)));

    $second = CompanyActions::run($this->company, new RecordIdentifierComplaint(IdentifierFingerprint::of($this->company->id, 'email', SES_ADDRESS)));

    expect($first->data['changed'] ?? null)->toBeTrue()
        ->and($second->data['changed'] ?? null)->toBeFalse()
        ->and(CompanyActions::events($this->company, 'person.identifier_complained'))->toHaveCount(1);
});

it('stížnost zapisuje jen systém: řemeslník ani parťák akcí neprojdou', function () {
    $message = sesDispatched($this->company);
    $identifier = sesEmailOf($this->company, $message);
    $user = Companies::user();
    Companies::addMember($this->company, $user);

    $tradesman = CompanyActions::run($this->company, new RecordIdentifierComplaint(IdentifierFingerprint::of($this->company->id, 'email', SES_ADDRESS)), actor: Actor::tradesman($this->company->id, (string) $user->id));
    $assistant = CompanyActions::run($this->company, new RecordIdentifierComplaint(IdentifierFingerprint::of($this->company->id, 'email', SES_ADDRESS)), actor: Actor::assistant($this->company->id));

    expect($tradesman->rejectionCode('ok'))->toBe('system_required')
        ->and($assistant->rejectionCode('ok'))->not->toBe('ok')
        ->and(sesComplainedAt($this->company, $identifier))->toBeNull()
        ->and(CompanyActions::events($this->company, 'person.identifier_complained'))->toBe([]);
});

it('štítek jiné firmy nezmění zprávu ani adresu této firmy; stížnost platí jen ve firmě ze štítku', function () {
    $message = sesDispatched($this->company);
    $identifier = sesEmailOf($this->company, $message);
    $other = Companies::create('Novák elektro');
    $writes = sesWrites($this->company);
    $otherWrites = sesWrites($other);

    sesNotify($this, sesEvent('Delivery', $message, company: $other->id))->assertNoContent();
    $otherAfterDelivery = sesWrites($other);
    sesNotify($this, sesEvent('Complaint', $message, sesComplaint(), company: $other->id))->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(sesComplainedAt($this->company, $identifier))->toBeNull()
        ->and(sesWrites($this->company))->toBe($writes)
        ->and($otherAfterDelivery)->toBe($otherWrites)
        ->and(CompanyActions::count($this->company, 'identifier_complaints'))->toBe(0)
        ->and(CompanyActions::count($other, 'identifier_complaints'))->toBe(1);
});

it('neověřená zpráva vrátí 401 a nic nezmění', function (Closure $envelope) {
    // Podvržené adresy certifikátu by „fungovaly“: odmítnout je musí kontrola adresy, ne chyba stažení.
    Http::fake(array_fill_keys(SES_FORGED_CERT_URLS, Http::response(sesKeys()['certificate'])));
    $message = sesDispatched($this->company);
    $writes = sesWrites($this->company);

    $response = sesPost($this, $envelope(sesEvent('Bounce', $message, sesBounce('Permanent'))));

    $response->assertUnauthorized();
    ApiContract::matches($response, 'POST', '/webhooks/ses/events');
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(sesWrites($this->company))->toBe($writes);
})->with([
    'neplatný podpis' => [fn (array $event) => sesEnvelope('Notification', ['Message' => (string) json_encode($event)], override: ['Message' => (string) json_encode([...$event, 'eventType' => 'Delivery'])])],
    'cizí téma s platným podpisem' => [fn (array $event) => sesEnvelope('Notification', ['Message' => (string) json_encode($event)], 'arn:aws:sns:eu-central-1:999999999999:cizi')],
    'certifikát mimo SNS' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[0]])],
    'certifikát z jiného regionu než téma' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[1]])],
    'certifikát na portu' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[2]])],
    'certifikát s přihlášením v adrese' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[3]])],
    'certifikát s jinou cestou' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[4]])],
    'certifikát s dotazem' => [fn (array $event) => sesNotification($event, override: ['SigningCertURL' => SES_FORGED_CERT_URLS[5]])],
    'podepsaný předmět změněný po podpisu' => [fn (array $event) => sesNotification($event, ['Subject' => 'Událost SES'], ['Subject' => 'Jiný předmět'])],
    'podpis verze 1 vydávaný za verzi 2' => [fn (array $event) => sesNotification($event, override: ['SignatureVersion' => '2'], version: '1')],
    'stará zpráva s platným podpisem' => [fn (array $event) => sesNotification($event, ['Timestamp' => now()->subHours(3)->utc()->format('Y-m-d\TH:i:s.v\Z')])],
    'neznámá verze podpisu' => [fn (array $event) => sesEnvelope('Notification', ['Message' => (string) json_encode($event)], override: ['SignatureVersion' => '3'])],
    'bez podpisu' => [fn (array $event) => sesEnvelope('Notification', ['Message' => (string) json_encode($event)], override: ['Signature' => null])],
]);

it('bez nastaveného tématu nepřijme nic', function () {
    $message = sesDispatched($this->company);
    config(['services.ses.events_topic_arn' => null]);

    sesNotify($this, sesEvent('Delivery', $message))->assertUnauthorized();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('certifikát za přesměrováním zprávu nepustí: přesměrování se nesleduje', function () {
    $message = sesDispatched($this->company);
    $redirected = 'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-eeee.pem';
    Http::fake([$redirected => Http::response('', 302, ['Location' => 'https://evil.example/cert.pem']), 'https://evil.example/*' => Http::response(sesKeys()['certificate'])]);

    sesNotify($this, sesEvent('Delivery', $message), ['SigningCertURL' => $redirected])->assertUnauthorized();

    Http::assertNotSent(fn (ClientRequest $request) => str_starts_with($request->url(), 'https://evil.example/'));
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('certifikát, který nejde stáhnout, zprávu nepustí; mimo adresu SNS se nesahá', function () {
    $message = sesDispatched($this->company);
    $missing = 'https://sns.eu-central-1.amazonaws.com/SimpleNotificationService-ffff.pem';
    Http::fake([$missing => Http::response('chyba', 500), 'http://sns.eu-central-1.amazonaws.com/*' => Http::response(sesKeys()['certificate'])]);

    sesNotify($this, sesEvent('Delivery', $message), ['SigningCertURL' => $missing])->assertUnauthorized();
    sesNotify($this, sesEvent('Delivery', $message), ['SigningCertURL' => $missing])->assertUnauthorized();
    sesNotify($this, sesEvent('Delivery', $message), ['SigningCertURL' => 'http://sns.eu-central-1.amazonaws.com/SimpleNotificationService-ffff.pem'])->assertUnauthorized();

    // Nestažený certifikát je krátce v cache: druhá zpráva se stejnou adresou nevolá SNS znovu.
    Http::assertSentCount(1);
    Http::assertNotSent(fn (ClientRequest $request) => str_starts_with($request->url(), 'http://'));
    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Sent);
});

it('potvrzení odběru tématu potvrdí na adrese SNS; adresu mimo SNS nevolá a SNS ho zopakuje', function () {
    sesPost($this, sesEnvelope('SubscriptionConfirmation', ['Message' => 'You have chosen to subscribe…', 'SubscribeURL' => SES_SUBSCRIBE_URL, 'Token' => 'abc']))->assertNoContent();

    Http::assertSent(fn (ClientRequest $request) => $request->url() === SES_SUBSCRIBE_URL);

    sesPost($this, sesEnvelope('SubscriptionConfirmation', ['Message' => 'x', 'SubscribeURL' => 'https://evil.example/confirm', 'Token' => 'abc']))->assertStatus(503);
    $otherRegion = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';
    sesPost($this, sesEnvelope('SubscriptionConfirmation', ['Message' => 'x', 'SubscribeURL' => $otherRegion, 'Token' => 'abc']))->assertStatus(503);

    Http::assertNotSent(fn (ClientRequest $request) => str_contains($request->url(), 'evil.example') || $request->url() === $otherRegion);
});

it('potvrzení odhlášení tématu jen potvrdí 204: nic nevolá a nic nezapíše', function () {
    $writes = sesWrites($this->company);

    sesPost($this, sesEnvelope('UnsubscribeConfirmation', ['Message' => 'You have chosen to deactivate…', 'SubscribeURL' => SES_SUBSCRIBE_URL, 'Token' => 'abc']))->assertNoContent();

    Http::assertNotSent(fn (ClientRequest $request) => $request->url() === SES_SUBSCRIBE_URL);
    expect(sesWrites($this->company))->toBe($writes);
});

it('podpis verze 1 (SHA1) a podepsaný předmět zprávu pustí', function (array $fields, string $version) {
    $message = sesDispatched($this->company);

    sesPost($this, sesNotification(sesEvent('Delivery', $message), $fields, version: $version))->assertNoContent();

    expect(Outbound::message($this->company, $message->id)->status)->toBe(OutboundStatus::Delivered);
})->with([
    'verze 1' => [[], '1'],
    'verze 2 s předmětem' => [['Subject' => 'Událost SES'], '2'],
]);

it('po stížnosti má složka místnosti fakt o stížnosti a zablokovaná adresa se nepočítá jako kontakt', function () {
    $message = sesDispatched($this->company);
    sesEmailOf($this->company, $message);
    $person = (string) Outbound::roomPerson($this->company, $message->room_id);
    $who = fn (): array => Dossiers::of($this->company, CueSubject::ROOM, $message->room_id)['who']['person'];
    $before = $who();

    // Čas stížnosti ve složce je v pásmu firmy (Praha), ať Bára pozná novou stížnost od staré.
    Carbon::setTestNow($complainedAt = CarbonImmutable::parse('2026-12-13 09:30:00', 'UTC'));
    CarbonImmutable::setTestNow($complainedAt);
    sesNotify($this, sesEvent('Complaint', $message, sesComplaint()))->assertNoContent();
    $after = $who();
    // Zbývá jen zablokovaný e-mail: telefon odebraný mimo aplikaci.
    DB::connection(Connections::OWNER)->table('person_identifiers')->where('person_id', $person)->where('type', 'phone')->delete();

    expect($before)->not->toHaveKey('spam_complaints')->and($before['contact']['recorded'])->toBe(['email', 'phone'])
        ->and($after['spam_complaints'] ?? null)->toBe([['type' => 'email', 'at' => '2026-12-13T10:30:00+01:00']])->and($after['contact']['recorded'])->toBe(['phone'])
        ->and($who()['contact']['recorded'])->toBe([]);
});

it('štítky zprávy nesou firmu, zprávu a pokus bez dvojtečky, kterou SES ve štítku nepřipustí', function () {
    $company = (string) Str::uuid();
    $tags = SesEvent::tags($company, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa:3');

    expect($tags)->toBe([SesEvent::TAG_COMPANY => $company, SesEvent::TAG_MESSAGE => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', SesEvent::TAG_ATTEMPT => '3'])
        ->and(implode('', $tags))->not->toContain(':');
});
