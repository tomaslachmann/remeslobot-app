<?php

use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\Inbound\Providers\Fake\FakeInboundEmail;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * E-mail na adresu parťáka do místnosti (#242) přes falešného poskytovatele: webhook podepsaný tajemstvím vygenerovaným
 * v testu. Žádná pošta, SES ani model se nevolá; karanténa zprávu čte až v jobu, stejně jako u SMS (#241).
 */

const INBOUND_CUSTOMER = 'jan.novak@example.cz';

beforeEach(function () {
    config(['email.inbound.domain' => 'bara.example', 'email.inbound.fake_secret' => bin2hex(random_bytes(32))]);
    $this->company = Companies::create('Hájek instalatérství');
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message;
    });
});

function assistantAddress(Company $company): string
{
    return $company->slug.'@bara.example';
}

/**
 * @param  list<string>  $to
 * @param  array<string, mixed>  $overrides
 */
function inboundEmail(array $to, array $overrides = []): string
{
    return json_encode([
        'message_id' => (string) Str::uuid(),
        'from' => INBOUND_CUSTOMER,
        'to' => $to,
        'subject' => 'Kapající baterie',
        'text' => 'Dobrý den, kdy byste mohl přijet?',
        ...$overrides,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

/** Pošle webhook; bez `$signature` s platným podpisem těla. */
function postInboundEmail(mixed $test, string $body, ?string $signature = null): TestResponse
{
    $signature ??= hash_hmac('sha256', $body, config('email.inbound.fake_secret'));
    $header = 'HTTP_'.strtoupper(str_replace('-', '_', FakeInboundEmail::SIGNATURE_HEADER));

    return $test->call('POST', '/api/webhooks/email/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', $header => $signature], $body);
}

/** @return array<string, int> Všechno, co přijatá zpráva založí; domain_events spouští tah Báry. */
function inboundEmailWrites(Company $company): array
{
    return collect(['persons', 'rooms', 'room_messages', 'domain_events', 'action_invocations'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

/** @return list<object> příchozí zprávy firmy */
function inboundEmailMessages(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'inbound')->orderBy('created_at')->get()->all());
}

/** @return list<string> texty varování v logu */
function inboundEmailWarnings(mixed $test): array
{
    return array_values(array_map(fn (MessageLogged $m) => $m->message, array_filter($test->logged, fn (MessageLogged $m) => $m->level === 'warning')));
}

it('e-mail od zákazníka je v jeho místnosti s kanálem e-mail a webhook dostane 204', function () {
    $response = postInboundEmail($this, inboundEmail([assistantAddress($this->company)], ['message_id' => 'm-1']));

    $response->assertNoContent();
    ApiContract::matches($response, 'POST', '/webhooks/email/inbound');
    [$message] = inboundEmailMessages($this->company);
    [$person, $address] = CompanyContext::run($this->company->id, fn () => [
        DB::table('rooms')->where('id', $message->room_id)->value('person_id'),
        DB::table('person_identifiers')->where('type', 'email')->value('value_normalized'),
    ]);
    expect($message)->toMatchArray(['channel' => 'email', 'provider' => 'fake', 'provider_message_id' => 'm-1', 'body' => "Kapající baterie\n\nDobrý den, kdy byste mohl přijet?", 'author_kind' => 'customer'])
        ->and($person)->not->toBeNull()
        ->and($message->author_person_id)->toBe($person)
        ->and($address)->toBe(INBOUND_CUSTOMER)
        ->and(CompanyActions::events($this->company, 'room.message_received'))->toHaveCount(1);
});

it('předmět nebo text sám je celá zpráva', function (string $subject, string $text, string $body) {
    postInboundEmail($this, inboundEmail([assistantAddress($this->company)], ['subject' => $subject, 'text' => $text]))->assertNoContent();

    expect(array_column(inboundEmailMessages($this->company), 'body'))->toBe([$body]);
})->with([
    'jen předmět' => ['Kdy přijedete?', " \n", 'Kdy přijedete?'],
    'jen text' => ['', 'Kdy přijedete?', 'Kdy přijedete?'],
]);

it('další e-mail téhož odesílatele jde do téže místnosti, velikost písmen v adresách nerozhoduje', function () {
    postInboundEmail($this, inboundEmail([assistantAddress($this->company)]))->assertNoContent();
    postInboundEmail($this, inboundEmail([strtoupper(assistantAddress($this->company))], ['from' => 'Jan.Novak@Example.cz']))->assertNoContent();

    $messages = inboundEmailMessages($this->company);
    expect($messages)->toHaveCount(2)
        ->and(array_unique(array_column($messages, 'room_id')))->toHaveCount(1);
});

it('opakovaný webhook nepřidá druhou zprávu ani druhý tah', function () {
    $body = inboundEmail([assistantAddress($this->company)]);
    postInboundEmail($this, $body)->assertNoContent();
    $writes = inboundEmailWrites($this->company);

    postInboundEmail($this, $body)->assertNoContent();

    expect(inboundEmailWrites($this->company))->toBe($writes)
        ->and($writes['room_messages'])->toBe(1);
});

it('opakovaný webhook po změně adresy zůstane ve firmě, která e-mail dostala poprvé', function () {
    $body = inboundEmail([assistantAddress($this->company)]);
    postInboundEmail($this, $body)->assertNoContent();
    $writes = inboundEmailWrites($this->company);
    config(['email.inbound.domain' => 'jina.example']);

    postInboundEmail($this, $body)->assertNoContent();

    expect(inboundEmailWrites($this->company))->toBe($writes);
});

it('e-mail dostane jen firma, na jejíž adresu přišel', function () {
    $other = Companies::create('Novák elektro');
    $before = inboundEmailWrites($other);

    postInboundEmail($this, inboundEmail([assistantAddress($this->company)]))->assertNoContent();

    expect(inboundEmailMessages($this->company))->toHaveCount(1)
        ->and(inboundEmailWrites($other))->toBe($before);
});

it('e-mail na parťáky dvou firem dostane každá firma jednou, i po opakování', function () {
    $other = Companies::create('Novák elektro');
    $body = inboundEmail([assistantAddress($this->company), assistantAddress($other), 'nekdo@example.cz', assistantAddress($other)]);

    postInboundEmail($this, $body)->assertNoContent();
    postInboundEmail($this, $body)->assertNoContent();

    expect(inboundEmailMessages($this->company))->toHaveCount(1)
        ->and(inboundEmailMessages($other))->toHaveCount(1);
});

it('e-mail na adresu, která nepatří žádné firmě, vrátí 503 a nic se nezapíše', function (Closure $to) {
    $before = inboundEmailWrites($this->company);

    $response = postInboundEmail($this, inboundEmail([$to($this->company)]));

    $response->assertStatus(503);
    ApiContract::matches($response, 'POST', '/webhooks/email/inbound');
    expect(inboundEmailWrites($this->company))->toBe($before)
        ->and(inboundEmailWarnings($this))->toBe(['Příchozí e-mail na adresu, která nepatří žádné firmě; poskytovatel ho zopakuje.'])
        ->and(array_map(fn (MessageLogged $m) => [$m->message, $m->context], $this->logged))->toContainNoPersonalData([INBOUND_CUSTOMER, 'Kapající baterie', 'Dobrý den, kdy byste mohl přijet?']);
})->with([
    'neznámé jméno' => [fn (Company $company) => 'nikdo@bara.example'],
    'správné jméno v cizí doméně' => [fn (Company $company) => $company->slug.'@example.cz'],
    'neplatná adresa' => [fn (Company $company) => $company->slug],
]);

it('neověřený webhook vrátí 401 a nic nezapíše', function (Closure $prepare) {
    $before = inboundEmailWrites($this->company);
    $body = inboundEmail([assistantAddress($this->company)]);

    $response = postInboundEmail($this, $body, $prepare($body));

    $response->assertUnauthorized();
    ApiContract::matches($response, 'POST', '/webhooks/email/inbound');
    expect(inboundEmailWrites($this->company))->toBe($before)
        ->and(inboundEmailWarnings($this))->toBe(['Webhook příchozího e-mailu odmítnut.']);
})->with([
    'cizí tajemství' => [fn (string $body) => hash_hmac('sha256', $body, 'cizi')],
    'podpis jiného těla' => [fn (string $body) => hash_hmac('sha256', $body.' ', config('email.inbound.fake_secret'))],
    'bez podpisu' => [fn (string $body) => ''],
    'bez nastaveného tajemství' => [function (string $body) {
        config(['email.inbound.fake_secret' => '']);

        return hash_hmac('sha256', $body, '');
    }],
    'falešný poskytovatel v provozu' => [function (string $body) {
        app()->detectEnvironment(fn () => 'production');

        return hash_hmac('sha256', $body, config('email.inbound.fake_secret'));
    }],
]);

it('e-mail od parťáka se do místnosti nevrací', function (Closure $from) {
    $other = Companies::create('Novák elektro');
    $before = inboundEmailWrites($this->company);

    postInboundEmail($this, inboundEmail([assistantAddress($this->company)], ['from' => $from($this->company, $other)]))->assertNoContent();

    expect(inboundEmailWrites($this->company))->toBe($before)
        ->and(inboundEmailWarnings($this))->toBe(['Příchozí e-mail z adresy parťáka se nepřijímá.']);
})->with([
    'vlastní adresa' => [fn (Company $company, Company $other) => assistantAddress($company)],
    'parťák jiné firmy' => [fn (Company $company, Company $other) => assistantAddress($other)],
    'odchozí adresa ovladače' => [fn (Company $company, Company $other) => strtoupper(FakeEmailSender::ADDRESS)],
]);

it('neplatná adresa odesílatele jde do místnosti bez člověka a její zprávy jsou v jedné', function () {
    postInboundEmail($this, inboundEmail([assistantAddress($this->company)], ['from' => 'MAILER-DAEMON']))->assertNoContent();
    postInboundEmail($this, inboundEmail([assistantAddress($this->company)], ['from' => 'mailer-daemon']))->assertNoContent();

    $messages = inboundEmailMessages($this->company);
    expect($messages)->toHaveCount(2)
        ->and(array_unique(array_column($messages, 'room_id')))->toHaveCount(1)
        ->and(array_column($messages, 'author_person_id'))->toBe([null, null]);
});

it('webhook, který není příchozí e-mail, dostane 204 a nic se nezapíše', function (array $overrides) {
    $before = inboundEmailWrites($this->company);

    postInboundEmail($this, inboundEmail([assistantAddress($this->company)], $overrides))->assertNoContent();

    expect(inboundEmailWrites($this->company))->toBe($before)
        ->and(inboundEmailWarnings($this))->toBe(['Webhook není příchozí e-mail; nic se nezapsalo.']);
})->with([
    'bez ID zprávy' => [['message_id' => ' ']],
    'bez příjemce' => [['to' => []]],
    'text není řetězec' => [['text' => ['Ahoj']]],
]);
