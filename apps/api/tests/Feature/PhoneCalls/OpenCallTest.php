<?php

use App\Domain\Company\Company;
use App\Domain\PhoneCalls\Actions\RecordPhoneCall;
use App\Domain\PhoneCalls\PhoneCall;
use App\Http\Middleware\Input\RequireValidUtf8;
use App\Http\Middleware\Internal\VerifyVoiceSignature;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\Contracts;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Voice\VoiceRequests;

/*
 * Začátek hovoru (#255): `POST /internal/phone/calls` podle schémat `phone/open-call.json` a `phone/error.json`.
 */

const CALLED = '+420910123456';
const CALLER = '+420777123456';

beforeEach(function () {
    [$this->company, $this->other] = Companies::two();
    $this->assign = fn (Company $company) => config(['vonage.assistant_number' => ['number' => CALLED, 'company_id' => $company->id]]);
    ($this->assign)($this->company);
    $this->request = ['call_id' => 'hovor-1', 'called_number' => CALLED, 'caller_number' => CALLER, 'started_at' => '2026-11-19T13:00:00.000Z'];
    $this->open = fn (array $change = []): TestResponse => VoiceRequests::post($this, '/internal/phone/calls', $change + $this->request);
});

/** @return list<PhoneCall> */
function phoneCallsOf(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(PhoneCall::query()->orderBy('call_id')->get()->all()));
}

/** Odpověď odpovídá definici kontraktu a má čekaný kód. */
function expectPhoneRejection(TestResponse $response, string $code): void
{
    $response->assertUnprocessable()->assertJsonPath('code', $code);
    expect(Contracts::phoneErrors('error#unprocessable', json_decode((string) $response->getContent())))->toBe([]);
}

it('založí hovor v místnosti volajícího, číslo uloží k novému člověku a žádnou zprávu nezapíše', function () {
    $response = ($this->open)()->assertOk();

    [$call] = phoneCallsOf($this->company);
    $personId = Rooms::room($this->company, (string) $call->room_id)->person_id;
    expect(Contracts::phoneErrors('open-call#response', json_decode((string) $response->getContent())))->toBe([])
        ->and($response->json())->toBe(['answer' => false])
        ->and($call->call_id)->toBe('hovor-1')
        ->and($call->started_at->equalTo('2026-11-19T13:00:00Z'))->toBeTrue()
        ->and(People::load($this->company, (string) $personId)['identifiers'])->toBe(['phone:'.CALLER])
        ->and(People::load($this->company, (string) $personId)['roles'])->toBe(['customer'])
        ->and(People::count($this->company, 'room_messages'))->toBe(0);
});

it('známého volajícího naváže na jeho místnost', function () {
    $personId = Rooms::sms($this->company, CALLER)->senderPersonId;
    ($this->open)()->assertOk();

    [$call] = phoneCallsOf($this->company);
    expect(Rooms::room($this->company, (string) $call->room_id)->person_id)->toBe($personId)
        ->and(People::count($this->company))->toBe(1)
        ->and(People::count($this->company, 'rooms'))->toBe(1)
        ->and(People::count($this->company, 'room_messages'))->toBe(1);
});

it('opakování vrátí uloženou odpověď a nezaloží nic, ani když se číslo mezitím přidělilo jinam', function () {
    ($this->open)()->assertOk();
    $invocations = Rooms::invocations($this->company);
    // Uložená odpověď, ne znovu složená: převzatý hovor z příkladu kontraktu, prázdné `properties` nástroje zůstanou `{}`.
    $answered = json_decode(Contracts::read('phone/open-call.json'), flags: JSON_THROW_ON_ERROR)->{'$defs'}->answered->examples[0];
    $answered->session->tools[0]->parameters_schema = (object) ['type' => 'object', 'properties' => new stdClass];
    CompanyActions::run($this->company, new RunStatement('update phone_calls set answer = ?', [json_encode($answered, JSON_THROW_ON_ERROR)]));

    foreach ([$this->company, $this->other] as $assigned) {
        ($this->assign)($assigned);
        $repeated = json_decode((string) ($this->open)()->assertOk()->getContent());
        expect($repeated)->toEqual($answered)->and(Contracts::phoneErrors('open-call#response', $repeated))->toBe([]);
    }
    config(['vonage.assistant_number' => null]);
    ($this->open)()->assertOk();

    expect(phoneCallsOf($this->company))->toHaveCount(1)
        ->and(phoneCallsOf($this->other))->toBe([])
        ->and(People::count($this->company))->toBe(1)
        ->and(People::count($this->company, 'rooms'))->toBe(1)
        // Jediný příkaz navíc je úprava odpovědi v tomhle testu.
        ->and(Rooms::invocations($this->company))->toBe($invocations + 1);
});

it('druhý hovor téhož člověka je nový hovor v téže místnosti', function () {
    ($this->open)()->assertOk();
    ($this->open)(['call_id' => 'hovor-2'])->assertOk();

    [$first, $second] = phoneCallsOf($this->company);
    expect($second->room_id)->toBe($first->room_id)->and(People::count($this->company))->toBe(1);
});

it('počet požadavků telefonu nic neomezuje: 429 by voice neopakovala', function () {
    $middleware = Route::getRoutes()->getByName('internal.phone.calls.open')?->gatherMiddleware();

    expect($middleware)->toBe([RequireValidUtf8::class, VerifyVoiceSignature::class]);
});

it('zápis už založeného hovoru ho nezdvojí ani nezmění', function () {
    ($this->open)()->assertOk();
    [$call] = phoneCallsOf($this->company);
    $result = CompanyActions::run($this->company, new RecordPhoneCall('hovor-1', null, CarbonImmutable::now()));

    [$stored] = $all = phoneCallsOf($this->company);
    expect($all)->toHaveCount(1)
        ->and($result->data)->toBe(['phone_call_id' => $call->id])
        ->and($stored->room_id)->toBe($call->room_id)
        ->and($stored->started_at->equalTo($call->started_at))->toBeTrue();
});

it('skryté a neplatné číslo založí hovor bez člověka a bez místnosti', function (?string $number) {
    ($this->open)(['caller_number' => $number])->assertOk();

    expect(phoneCallsOf($this->company)[0]->room_id)->toBeNull()
        ->and(People::count($this->company))->toBe(0)
        ->and(People::count($this->company, 'rooms'))->toBe(0);
})->with(['skryté' => null, 'mimo plán číslování' => '+4201234567']);

it('soukromé číslo řemeslníka se nepřebírá a člověk ani místnost z něj nevznikne', function () {
    config(['contacts.master_secret' => str_repeat('a', 64)]);
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    ManualPrivateMarks::mark($this->company->id, $user->id, CALLER);

    ($this->open)()->assertOk()->assertExactJson(['answer' => false]);
    expect(phoneCallsOf($this->company)[0]->room_id)->toBeNull()
        ->and(People::count($this->company))->toBe(0)
        ->and(People::count($this->company, 'rooms'))->toBe(0);
});

it('číslo, které nepatří žádné firmě, odmítne a nic nezaloží', function () {
    expectPhoneRejection(($this->open)(['called_number' => '+420910123457']), 'unknown_number');
    expect(phoneCallsOf($this->company))->toBe([]);
});

it('tělo mimo schéma odmítne', function (array $change) {
    $body = $change + $this->request;
    expect(Contracts::phoneErrors('open-call#request', json_decode((string) json_encode($body))))->not->toBe([]);

    expectPhoneRejection(($this->open)($change), 'invalid_request');
    expect(phoneCallsOf($this->company))->toBe([])->and(People::count($this->company))->toBe(0);
})->with([
    'ID hovoru se znakem, který mění cestu' => [['call_id' => 'hovor/1']],
    'prázdné ID hovoru' => [['call_id' => '']],
    'ID hovoru delší než 255 znaků' => [['call_id' => str_repeat('a', 256)]],
    'ID hovoru jako číslo' => [['call_id' => 1]],
    'volané číslo null' => [['called_number' => null]],
    'volané číslo bez +' => [['called_number' => '420910123456']],
    'volající prázdný text' => [['caller_number' => '']],
    'volající s mezerami' => [['caller_number' => ' '.CALLER.' ']],
    'volající s mezinárodním 00' => [['caller_number' => '00420777123456']],
    'čas s posunem' => [['started_at' => '2026-11-19T14:00:00+01:00']],
    'čas, který není' => [['started_at' => '2026-11-19T25:00:00Z']],
    'den, který není' => [['started_at' => '2026-02-30T10:00:00Z']],
    'čas slovy' => [['started_at' => 'tomorrow']],
    'pole navíc' => [['room_id' => 'x']],
]);

it('chybějící pole a tělo, které není objekt, odmítne', function () {
    foreach (array_keys($this->request) as $field) {
        expectPhoneRejection(VoiceRequests::post($this, '/internal/phone/calls', array_diff_key($this->request, [$field => true])), 'invalid_request');
    }
    foreach (['', 'null', '[]', '"text"', '{"call_id":'] as $body) {
        expectPhoneRejection(VoiceRequests::post($this, '/internal/phone/calls', $body), 'invalid_request');
    }
    expect(phoneCallsOf($this->company))->toBe([]);
});

it('příklady požadavku z kontraktu přijme, i čas bez zlomku a s nanosekundami', function () {
    $examples = json_decode(Contracts::read('phone/open-call.json'), true, flags: JSON_THROW_ON_ERROR)['$defs']['request']['examples'];
    $times = [['call_id' => 'cas-1', 'started_at' => '2026-11-19T13:00:00Z'], ['call_id' => 'cas-2', 'started_at' => '2026-11-19T13:00:00.123456789Z']];
    foreach ([...$examples, ...$times] as $example) {
        ($this->open)($example)->assertOk();
    }
    expect(phoneCallsOf($this->company))->toHaveCount(count($examples) + 2);
});

it('tělo s neplatným UTF-8 má vlastní kód', function () {
    expectPhoneRejection(VoiceRequests::post($this, '/internal/phone/calls', "{\"call_id\":\"\xff\"}"), 'invalid_utf8');
});

it('bez platného podpisu nic nezaloží', function () {
    config(['services.voice.request_secret' => VoiceRequests::SECRET]);
    $response = VoiceRequests::send($this, 'POST', '/internal/phone/calls', (string) json_encode($this->request), (string) time(), str_repeat('0', 64));

    $response->assertUnauthorized()->assertJsonPath('code', 'invalid_signature');
    expect(phoneCallsOf($this->company))->toBe([])->and(People::count($this->company))->toBe(0);
});

it('čísla nejdou do logu ani do hovoru a jeho příkazu', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
        $logged[] = [$message->message, $message->context];
    });
    ($this->open)()->assertOk();
    ($this->open)(['call_id' => 'hovor-2', 'caller_number' => '+4201234567'])->assertOk();
    ($this->open)(['call_id' => 'hovor-3', 'called_number' => '+420910123457'])->assertUnprocessable();
    ($this->open)(['call_id' => 'hovor 4'])->assertUnprocessable();

    $stored = CompanyContext::run($this->company->id, fn () => [
        DB::table('phone_calls')->get()->all(),
        DB::table('action_invocations')->where('command_type', RecordPhoneCall::class)->get(['input', 'result'])->all(),
    ]);
    expect($logged)->not->toBe([])
        ->and($logged)->toContainNoPersonalData([CALLER, CALLED, '+420910123457'])
        ->and(json_encode($logged))->not->toContain('1234567')
        ->and($stored)->toContainNoPersonalData([CALLER, CALLED]);
});

it('izolace firem: hovor na místnost cizí firmy je 404, cizí hovor není vidět a RLS nepustí cizí ani přímý zápis', function () {
    $foreignRoom = (string) Rooms::sms($this->other, CALLER)->roomId;
    ($this->open)()->assertOk();
    $row = fn (Company $company, ?string $room = null) => ['id' => (string) Str::uuid7(), 'company_id' => $company->id, 'call_id' => 'hovor-9', 'room_id' => $room, 'started_at' => now(), 'answer' => '{}'];

    expect(fn () => CompanyActions::run($this->company, new RecordPhoneCall('hovor-9', $foreignRoom, CarbonImmutable::now())))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($this->company, 'phone_calls'))->toBe(1)
        ->and(CompanyActions::count($this->other, 'phone_calls'))->toBe(0)
        ->and(fn () => CompanyActions::run($this->company, new InsertRow('phone_calls', $row($this->company, $foreignRoom))))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => CompanyActions::run($this->other, new InsertRow('phone_calls', $row($this->company))))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => CompanyContext::run($this->company->id, fn () => DB::table('phone_calls')->insert($row($this->company))))->toThrow(QueryException::class);
});
