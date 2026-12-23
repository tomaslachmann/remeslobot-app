<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\SetPhoneRegion;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Http\IdempotencyKey;

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

function contactHashes(string $company, string $user): array
{
    return CompanyContext::run($company, fn () => UserContext::run($user, fn () => Contacts::hashes($user)->pluck('hmac')->all()));
}

function syncContacts(string $company, string $user, array $added, int $version = 0, string $access = 'all'): void
{
    ContactQuestions::grantAccess($company, $user);
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SyncContacts($access, $added, [], $version)));
}

it('vrátí jen vlastní stabilní klíč, oddělený podle uživatele i firmy, bez cachování a zápisu do logu', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ['token' => $secondToken, 'user' => $second] = CompanyDetailsApi::owner($this);
    $firm = Companies::find($company);
    Companies::addMember($firm, $second, 'member');
    [$other] = Companies::two();
    Companies::addMember($other, $user);
    $url = "/api/companies/{$company}/contacts/key";
    $key = $this->withToken($token)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('key_hex');
    expect($key)->toMatch('/^[a-f0-9]{64}$/');
    $expected = hash_hmac('sha256', "remeslobot:contacts:v1:{$company}:{$user->id}", config('contacts.master_secret'));
    expect($key)->toBe($expected);
    $this->withToken($token)->getJson($url)->assertJsonPath('key_hex', $key);
    expect($this->withToken($secondToken)->getJson($url)->assertOk()->json('key_hex'))->not->toBe($key)
        ->and($this->withToken($token)->getJson("/api/companies/{$other->id}/contacts/key")->assertOk()->json('key_hex'))->not->toBe($key);
    $records = CompanyContext::run($company, fn () => DB::table('action_invocations')->get()->toJson());
    expect($records)->not->toContain($key)->not->toContain(config('contacts.master_secret'));
});

it('synchronizuje rozdíly přes kontrakt, opakování neopakuje zápis a zastaralou dávku odmítne', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ContactQuestions::grantAccess($company, $user->id);
    $url = "/api/companies/{$company}/contacts";
    $this->withToken($token)->getJson($url)->assertExactJson(['access' => 'none', 'version' => 0, 'phone_region' => 'CZ']);
    $first = str_repeat('a', 64);
    $second = str_repeat('b', 64);
    $body = ['access' => 'all', 'added' => [$first, $first], 'removed' => [], 'version' => 0];
    $headers = IdempotencyKey::header();
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertExactJson(['access' => 'all', 'version' => 1]);
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertJsonPath('version', 1);
    $this->withToken($token)->putJson($url, [...$body, 'added' => [$second]], IdempotencyKey::header())->assertConflict();
    $this->withToken($token)->putJson($url, ['access' => 'all', 'added' => [$second], 'removed' => [$first], 'version' => 1], IdempotencyKey::header())->assertOk();
    expect(contactHashes($company, $user->id))->toBe([$second]);
});

it('odebrání přístupu smaže hashe i všechny starší dávky a starý klíč dávku neobnoví', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ContactQuestions::grantAccess($company, $user->id);
    $url = "/api/companies/{$company}/contacts";
    $hash = str_repeat('a', 64);
    $headers = IdempotencyKey::header();
    $body = ['access' => 'all', 'added' => [$hash], 'removed' => [], 'version' => 0];
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk();
    $this->withToken($token)->putJson($url, ['access' => 'none', 'added' => [], 'removed' => [], 'version' => 1], IdempotencyKey::header())->assertOk();
    expect(contactHashes($company, $user->id))->toBe([]);
    $inputs = CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', SyncContacts::class)->pluck('input')->toJson());
    expect($inputs)->not->toContain($hash);
    $this->withToken($token)->putJson($url, $body, $headers)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    expect(contactHashes($company, $user->id))->toBe([]);
});

it('stav nese telefonní region firmy: podle něj telefon převede čísla bez předvolby stejně jako server', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    expect(app(Actions::class)->run(Actor::tradesman($company, $user->id), new SetPhoneRegion('SK', Companies::find($company)->version))->ok())->toBeTrue();

    $this->withToken($token)->getJson("/api/companies/{$company}/contacts")->assertOk()->assertJsonPath('phone_region', 'SK');
});

it('omezený přístup zahodí dřívější plný seznam a reset nahradí vlastní seznam', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    syncContacts($company, $user->id, [str_repeat('a', 64)]);
    $url = "/api/companies/{$company}/contacts";
    $this->withToken($token)->putJson($url, ['access' => 'limited', 'added' => [str_repeat('b', 64)], 'removed' => [], 'version' => 1], IdempotencyKey::header())->assertOk();
    expect(contactHashes($company, $user->id))->toBe([str_repeat('b', 64)]);
    $this->withToken($token)->putJson($url, ['access' => 'limited', 'added' => [], 'removed' => [], 'version' => 2, 'reset' => true], IdempotencyKey::header())->assertOk();
    expect(contactHashes($company, $user->id))->toBe([]);
});

it('při výmazu člověka smaže jeho HMAC u každého člena, jiné číslo a firma zůstanou', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $second = Companies::user();
    Companies::addMember(Companies::find($company), $second, 'member');
    [$other] = Companies::two();
    Companies::addMember($other, $user);
    $person = app(Actions::class)->run(Actor::system($company), new CreatePerson('individual'))->data['person_id'];
    app(Actions::class)->run(Actor::system($company), new AddPersonIdentifier($person, 'phone', '777 123 456'));
    $phone = '+420777123456';
    $hash = fn (string $firm, string $member) => CompanyContext::run($firm, fn () => hash_hmac('sha256', $phone, app(ContactKeys::class)->forUser($member)));
    $firstHash = $hash($company, $user->id);
    $secondHash = $hash($company, $second->id);
    expect($firstHash)->not->toBe($secondHash);
    syncContacts($company, $user->id, [$firstHash, str_repeat('b', 64)]);
    syncContacts($company, $second->id, [$secondHash]);
    syncContacts($other->id, $user->id, [$hash($other->id, $user->id)]);
    app(Actions::class)->run(Actor::system($company), new ErasePersonContacts($person));
    expect(contactHashes($company, $user->id))->toBe([str_repeat('b', 64)])
        ->and(contactHashes($company, $second->id))->toBe([])
        ->and(contactHashes($other->id, $user->id))->toHaveCount(1);
    $inputs = CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', SyncContacts::class)->pluck('input')->toJson());
    expect($inputs)->not->toContain($firstHash)->not->toContain($secondHash);
    UserContext::run($user->id, function () use ($company, $firstHash) {
        expect(app(Actions::class)->run(Actor::tradesman($company, UserContext::active()), new SyncContacts('all', [$firstHash], [], 1))->outcome->value)->toBe('conflict');
    });
});

it('RLS skryje hashe i stav kolegy a jiné firmy, API proti cizí firmě i člověku vrátí 404', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    [$other] = Companies::two();
    $second = Companies::user();
    Companies::addMember(Companies::find($company), $second, 'member');
    syncContacts($company, $second->id, [str_repeat('a', 64)]);
    $seen = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => [DB::table('contact_hashes')->count(), DB::table('contact_syncs')->count()]));
    expect($seen)->toBe([0, 0]);
    foreach (["/api/companies/{$other->id}/contacts", "/api/companies/{$other->id}/contacts/key"] as $url) {
        $this->withToken($token)->getJson($url)->assertNotFound();
    }
    $this->withToken($token)->putJson("/api/companies/{$other->id}/contacts", ['access' => 'none', 'added' => [], 'removed' => [], 'version' => 0], IdempotencyKey::header())->assertNotFound();
    $person = app(Actions::class)->run(Actor::system($other->id), new CreatePerson('individual'))->data['person_id'];
    expect(fn () => app(Actions::class)->run(Actor::system($company), new ErasePersonContacts($person)))->toThrow(ModelNotFoundException::class);
    expect(contactHashes($company, $second->id))->toBe([str_repeat('a', 64)]);
    $policies = DB::select("select relname, relrowsecurity, relforcerowsecurity from pg_class where relname in ('contact_hashes', 'contact_syncs')");
    foreach ($policies as $policy) {
        expect($policy->relrowsecurity)->toBeTrue()->and($policy->relforcerowsecurity)->toBeTrue();
    }
});

it('odmítne neautentizované požadavky, neplatné hashe, chybějící idempotenci a nedostatečné tajemství', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $url = "/api/companies/{$company}/contacts";
    $this->withToken('invalid')->getJson($url.'/key')->assertUnauthorized();
    $body = ['access' => 'all', 'added' => ['+420777123456'], 'removed' => [], 'version' => 0];
    $this->withToken($token)->putJson($url, $body, IdempotencyKey::header())->assertUnprocessable();
    $this->withToken($token)->putJson($url, [...$body, 'added' => []])->assertUnprocessable();
    $this->withToken($token)->putJson($url, [...$body, 'access' => 'none', 'added' => [str_repeat('a', 64)]], IdempotencyKey::header())->assertUnprocessable();
    config(['contacts.master_secret' => '']);
    $this->withToken($token)->getJson($url.'/key')->assertStatus(500);
    expect(contactHashes($company, $user->id))->toBe([]);
});

function syncInputs(string $company): string
{
    return CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', SyncContacts::class)->pluck('input')->toJson());
}

it('stejný hash v added i removed dávku odmítne bez zápisu', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $hash = str_repeat('a', 64);

    $result = UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company, $user->id), new SyncContacts('all', [$hash], [$hash], 0)));

    expect($result->outcome)->toBe(Outcome::Rejected)->and($result->data['code'])->toBe('invalid_contact_sync')
        ->and(contactHashes($company, $user->id))->toBe([])
        ->and(CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => Contacts::state($user->id)->exists())))->toBeFalse();
});

it('ve vstupech nechá jen poslední úspěšnou dávku a tu jde dál zopakovat se stejným klíčem', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ContactQuestions::grantAccess($company, $user->id);
    $url = "/api/companies/{$company}/contacts";
    $first = str_repeat('a', 64);
    $second = str_repeat('b', 64);
    $this->withToken($token)->putJson($url, ['access' => 'all', 'added' => [$first], 'removed' => [], 'version' => 0], IdempotencyKey::header())->assertOk();
    $headers = IdempotencyKey::header();
    $body = ['access' => 'all', 'added' => [$second], 'removed' => [], 'version' => 1];
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertJsonPath('version', 2);
    expect(syncInputs($company))->not->toContain($first)->toContain($second);
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertJsonPath('version', 2);
});

it('odebrání přístupu u jednoho člena nevyprázdní vstupy kolegy', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $second = Companies::user();
    Companies::addMember(Companies::find($company), $second, 'member');
    syncContacts($company, $user->id, [str_repeat('a', 64)]);
    syncContacts($company, $second->id, [str_repeat('b', 64)]);
    syncContacts($company, $user->id, [], 1, 'none');
    expect(syncInputs($company))->not->toContain(str_repeat('a', 64))->toContain(str_repeat('b', 64))
        ->and(contactHashes($company, $second->id))->toBe([str_repeat('b', 64)]);
});

it('kontakty nesynchronizuje parťák za řemeslníka ani jiný člen a výmaz spustí jen systém', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $second = Companies::user();
    Companies::addMember(Companies::find($company), $second, 'member');
    syncContacts($company, $user->id, [str_repeat('a', 64)]);
    $attempts = [Actor::assistantFor($company, $user->id), Actor::tradesman($company, $second->id)];
    foreach ($attempts as $actor) {
        $result = UserContext::run($user->id, fn () => app(Actions::class)->run($actor, new SyncContacts('none', [], [], 1)));
        expect($result->rejectionCode(''))->toBe('member_required');
    }
    expect(contactHashes($company, $user->id))->toBe([str_repeat('a', 64)]);
    $person = app(Actions::class)->run(Actor::system($company), new CreatePerson('individual'))->data['person_id'];
    $erase = UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company, $user->id), new ErasePersonContacts($person)));
    expect($erase->rejectionCode(''))->toBe('system_required');
});

it('odmítne tajemství kratší než 32 bajtů', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    config(['contacts.master_secret' => str_repeat('x', 31)]);
    expect(fn () => CompanyContext::run($company, fn () => app(ContactKeys::class)->forUser($user->id)))->toThrow(LogicException::class);
    config(['contacts.master_secret' => str_repeat('x', 32)]);
    expect(CompanyContext::run($company, fn () => app(ContactKeys::class)->hash($user->id, '+420777123456')))->toMatch('/^[a-f0-9]{64}$/');
});
