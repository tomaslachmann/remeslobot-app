<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Http\RateLimits;
use App\Support\Network\ClientAddress;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\Sms\VonageWebhooks;

/*
 * Příchozí SMS z Vonage do místnosti (#241): nahraná těla webhooků Messages API (pole z #17), podpis
 * vlastním vygenerovaným tajemstvím. Skutečný Vonage ani model se nevolá; karanténa je v testech pevná.
 */

const VONAGE_ASSISTANT_NUMBER = '420228880000';
const VONAGE_CUSTOMER_NUMBER = '420777123456';

beforeEach(function () {
    $this->secret = VonageWebhooks::configureSecret();
    $this->company = Companies::create('Hájek instalatérství');
    vonageAssignNumber($this->company);
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message;
    });
});

function vonageAssignNumber(Company $company): void
{
    config(['vonage.assistant_number' => ['number' => '+'.VONAGE_ASSISTANT_NUMBER, 'company_id' => $company->id]]);
}

function vonageInboundSms(string $text = 'Dobrý den, kape mi baterie.', ?string $uuid = null, string $from = VONAGE_CUSTOMER_NUMBER, string $to = VONAGE_ASSISTANT_NUMBER): string
{
    return VonageWebhooks::inboundSms($from, $to, $text, $uuid ?? (string) Str::uuid());
}

/** @return array<string, int> Všechno, co přijatá zpráva založí; domain_events spouští tah Báry. */
function vonageInboundWrites(Company $company): array
{
    return collect(['persons', 'rooms', 'room_messages', 'domain_events', 'action_invocations'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

/** @return list<object> příchozí zprávy firmy */
function vonageInboundMessages(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'inbound')->orderBy('created_at')->get()->all());
}

/** @return list<string> texty zpráv logu na úrovni `warning` */
function vonageWarnings(mixed $test): array
{
    return array_values(array_map(fn (MessageLogged $m) => $m->message, array_filter($test->logged, fn (MessageLogged $m) => $m->level === 'warning')));
}

it('SMS od zákazníka je v jeho místnosti s kanálem SMS a webhook dostane 204', function () {
    $uuid = (string) Str::uuid();
    $response = VonageWebhooks::post($this, vonageInboundSms('Kape mi baterie v koupelně.', $uuid), $this->secret);

    $response->assertNoContent();
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/inbound');
    [$message] = vonageInboundMessages($this->company);
    $person = CompanyContext::run($this->company->id, fn () => DB::table('rooms')->where('id', $message->room_id)->value('person_id'));
    expect($message)->toMatchArray(['channel' => 'sms', 'provider' => 'vonage', 'provider_message_id' => $uuid, 'body' => 'Kape mi baterie v koupelně.', 'author_kind' => 'customer'])
        ->and($person)->not->toBeNull()
        ->and($message->author_person_id)->toBe($person)
        ->and(CompanyActions::events($this->company, 'room.message_received'))->toHaveCount(1);
});

it('SMS z čísla, které má vlastník firmy jen v kontaktech telefonu, nezaloží nic a webhook dostane 204; kontakty člena nerozhodují', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    // Člen je starší než vlastník: v pořadí členství i uživatelů je první.
    [$member, $owner] = [Companies::user(), Companies::user()];
    Companies::addMember($this->company, $member, 'member');
    Companies::addMember($this->company, $owner);
    ManualPrivateMarks::inContacts($this->company->id, $owner->id, '+'.VONAGE_CUSTOMER_NUMBER);
    ManualPrivateMarks::inContacts($this->company->id, $member->id, '+420777123457');
    $before = vonageInboundWrites($this->company);

    VonageWebhooks::post($this, vonageInboundSms('Přijedeš v neděli?'), $this->secret)->assertNoContent();
    expect(vonageInboundWrites($this->company))->toBe($before);

    VonageWebhooks::post($this, vonageInboundSms(from: '420777123457'), $this->secret)->assertNoContent();
    expect(vonageInboundMessages($this->company))->toHaveCount(1);
});

it('druhé SMS téhož zákazníka jdou do téže místnosti', function () {
    VonageWebhooks::post($this, vonageInboundSms('První.'), $this->secret)->assertNoContent();
    VonageWebhooks::post($this, vonageInboundSms('Druhá.'), $this->secret)->assertNoContent();

    expect(array_unique(array_column(vonageInboundMessages($this->company), 'room_id')))->toHaveCount(1);
});

it('opakovaný webhook se stejným message_uuid nevytvoří druhou zprávu ani druhý tah a dostane 2xx', function () {
    $body = vonageInboundSms(uuid: (string) Str::uuid());
    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    $writes = vonageInboundWrites($this->company);

    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();

    expect(vonageInboundWrites($this->company))->toBe($writes)
        ->and($writes['room_messages'])->toBe(1)
        ->and(CompanyActions::events($this->company, 'room.message_received'))->toHaveCount(1);
});

it('opakovaný webhook po přidělení čísla jiné firmě zůstane ve firmě, která zprávu dostala poprvé', function () {
    $body = vonageInboundSms(uuid: (string) Str::uuid());
    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();
    $other = Companies::create('Novák elektro');
    $otherBefore = vonageInboundWrites($other);
    vonageAssignNumber($other);

    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();

    expect(vonageInboundMessages($this->company))->toHaveCount(1)
        ->and(vonageInboundWrites($other))->toBe($otherBefore);
});

it('SMS na číslo, které není číslem parťáka, vrátí 5xx a nic se nezapíše', function () {
    $uuid = (string) Str::uuid();
    $before = vonageInboundWrites($this->company);

    $response = VonageWebhooks::post($this, vonageInboundSms(uuid: $uuid, to: '420228889999'), $this->secret);

    $response->assertStatus(503);
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/inbound');
    expect(vonageInboundWrites($this->company))->toBe($before)
        ->and(InboundDelivery::companyFor('vonage', $uuid, null))->toBeNull()
        ->and(vonageWarnings($this))->toBe(['Příchozí SMS na číslo, které nepatří žádné firmě; Vonage ji zopakuje.'])
        // Stopa pro dohledání: ID zprávy a naše číslo, nic ze zprávy ani od odesílatele.
        ->and(collect($this->logged)->firstWhere('level', 'warning')->context)->toBe(['message_uuid' => $uuid, 'to' => '420228889999'])
        ->and(array_map(fn (MessageLogged $m) => [$m->message, $m->context], $this->logged))->toContainNoPersonalData([VONAGE_CUSTOMER_NUMBER, 'Dobrý den, kape mi baterie.']);
});

it('neplatný podpis vrátí 401 a nic se nezapíše', function (?string $secret) {
    $uuid = (string) Str::uuid();
    $before = vonageInboundWrites($this->company);

    $response = VonageWebhooks::post($this, vonageInboundSms(uuid: $uuid), $secret);

    $response->assertUnauthorized();
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/inbound');
    expect(vonageInboundWrites($this->company))->toBe($before)
        ->and(InboundDelivery::companyFor('vonage', $uuid, null))->toBeNull();
})->with([
    'cizí tajemství' => [bin2hex(random_bytes(32))],
    'bez podpisu' => [null],
]);

it('SMS z čísla parťáka se nezapíše, webhook dostane 2xx a log nemá čísla', function () {
    $before = vonageInboundWrites($this->company);

    VonageWebhooks::post($this, vonageInboundSms('Ozvu se zítra.', from: VONAGE_ASSISTANT_NUMBER), $this->secret)->assertNoContent();

    expect(vonageInboundWrites($this->company))->toBe($before)
        ->and(vonageWarnings($this))->toBe(['Příchozí SMS z čísla parťáka se nepřijímá.'])
        ->and(array_map(fn (MessageLogged $m) => [$m->message, $m->context], $this->logged))->toContainNoPersonalData([VONAGE_ASSISTANT_NUMBER, VONAGE_CUSTOMER_NUMBER]);
});

it('alfanumerický odesílatel jde do místnosti bez člověka a jeho zprávy jsou v jedné', function () {
    VonageWebhooks::post($this, vonageInboundSms('Váš kredit je nízký.', from: 'VODAFONE'), $this->secret)->assertNoContent();
    VonageWebhooks::post($this, vonageInboundSms('Dobijte si kredit.', from: 'VODAFONE'), $this->secret)->assertNoContent();

    $messages = vonageInboundMessages($this->company);
    $rooms = array_values(array_unique(array_column($messages, 'room_id')));
    expect($messages)->toHaveCount(2)
        ->and($rooms)->toHaveCount(1)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('rooms')->where('id', $rooms[0])->value('person_id')))->toBeNull()
        ->and(array_column($messages, 'author_person_id'))->toBe([null, null]);
});

it('webhook, který není příchozí SMS, dostane 2xx a nic se nezapíše', function (array $overrides) {
    $before = vonageInboundWrites($this->company);
    $body = VonageWebhooks::inboundSms(VONAGE_CUSTOMER_NUMBER, VONAGE_ASSISTANT_NUMBER, 'Ahoj', (string) Str::uuid(), $overrides);

    VonageWebhooks::post($this, $body, $this->secret)->assertNoContent();

    expect(vonageInboundWrites($this->company))->toBe($before)
        ->and(vonageWarnings($this))->toBe(['Webhook Vonage není příchozí SMS; nic se nezapsalo.']);
})->with([
    'jiný kanál' => [['channel' => 'whatsapp']],
    'bez message_uuid' => [['message_uuid' => null]],
    'text není řetězec' => [['text' => ['Ahoj']]],
]);

it('nad limitem adresy vrátí 429 dřív než podpis a odmítnutí je warning v logu', function () {
    RateLimiter::increment(md5(RateLimits::VONAGE_WEBHOOK.'vonage-webhook:address:'.ClientAddress::key('127.0.0.1')), 60, 600);
    $before = vonageInboundWrites($this->company);

    $response = VonageWebhooks::post($this, vonageInboundSms(), $this->secret);

    $response->assertTooManyRequests();
    ApiContract::matches($response, 'POST', '/webhooks/vonage/messages/inbound');
    expect(vonageInboundWrites($this->company))->toBe($before)
        ->and(vonageWarnings($this))->toBe(['Webhook Vonage odmítnut.']);
});
