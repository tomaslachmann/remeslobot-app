<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

function classifyContact(string $company, string $number = '777 123 456'): array
{
    return CompanyContext::run($company, fn () => app(Contacts::class)->resolve($number));
}

function classifiedHash(string $company, string $user, string $number = '+420777123456'): string
{
    return CompanyContext::run($company, fn () => hash_hmac('sha256', $number, app(ContactKeys::class)->forUser($user)));
}

function classifiedSync(string $company, string $user, string $access = 'all', array $hashes = []): void
{
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SyncContacts($access, $hashes, [], 0)));
}

function classifiedPrivate(string $company, string $user, string $hash): void
{
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SetContactPrivacy($hash, true)));
}

function classifiedPerson(string $company, bool $customer = true): string
{
    $person = app(Actions::class)->run(Actor::system($company), new CreatePerson('individual'))->data['person_id'];
    app(Actions::class)->run(Actor::system($company), new AddPersonIdentifier($person, 'phone', '+420777123456'));
    if ($customer) {
        app(Actions::class)->run(Actor::system($company), new AddPersonRole($person, PersonRole::Customer));
    }

    return $person;
}

it('číslo z kontaktů bez člověka není soukromé, dokud ho řemeslník výslovně nepotvrdí', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $hash = classifiedHash($company, $user->id);
    classifiedSync($company, $user->id, hashes: [$hash]);
    expect(classifyContact($company))->toBe(['classification' => 'unknown', 'questions' => []]);
    $body = ['hmac' => $hash, 'private' => true];
    $headers = IdempotencyKey::header();
    $url = "/api/companies/{$company}/contacts/privacy";
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertJsonPath('private', true);
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk();
    expect(classifyContact($company, '+420 777 123 456'))->toBe(['classification' => 'private', 'questions' => []]);
    $this->withToken($token)->putJson($url, ['hmac' => $hash, 'private' => false], IdempotencyKey::header())->assertOk();
    expect(classifyContact($company)['classification'])->toBe('unknown');
});

it('neznámé číslo při omezeném a chybějícím přístupu je nevím; při plném přístupu bez shody pracovní', function (string $access, string $expected) {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id, $access);
    expect(classifyContact($company)['classification'])->toBe($expected);
})->with([['limited', 'unknown'], ['none', 'unknown'], ['all', 'work']]);

it('bez souhlasu a bez nastaveného hlavního tajemství vrátí nevím, ne pracovní', function () {
    ['company' => $company] = CompanyDetailsApi::owner($this);
    config(['contacts.master_secret' => null]);
    expect(classifyContact($company)['classification'])->toBe('unknown');
});

it('známý zákazník je pracovní i při omezeném přístupu, neplatné číslo se odmítne', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id, 'limited');
    classifiedPerson($company);
    expect(classifyContact($company)['classification'])->toBe('work');
    expect(fn () => classifyContact($company, 'not a phone'))->toThrow(InvalidIdentifier::class);
});

it('u soukromého zákazníka nabídne otázku jednou pro člověka i více čísel a zapamatuje odpověď', function (bool $useForWork, string $expected) {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    $person = classifiedPerson($company);
    app(Actions::class)->run(Actor::system($company), new AddPersonIdentifier($person, 'phone', '+420777123457'));
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id, '+420777123457'));
    expect(classifyContact($company))->toBe(['classification' => 'unknown', 'questions' => [['user_id' => $user->id, 'person_id' => $person]]]);
    expect(classifyContact($company))->toBe(['classification' => 'unknown', 'questions' => []]);
    expect(classifyContact($company, '+420777123457')['questions'])->toBe([]);
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => [['person_id' => $person]]]);
    $url = "/api/companies/{$company}/contacts/questions/{$person}";
    $headers = IdempotencyKey::header();
    $this->withToken($token)->putJson($url, ['use_for_work' => $useForWork], $headers)->assertOk();
    $this->withToken($token)->putJson($url, ['use_for_work' => $useForWork], $headers)->assertOk();
    expect(classifyContact($company)['classification'])->toBe($expected)
        ->and(classifyContact($company, '+420777123457')['classification'])->toBe($expected)
        ->and(classifyContact($company)['questions'])->toBe([]);
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => []]);
})->with([[true, 'work'], [false, 'private']]);

it('stejný hash vložený kolegovi se nespojí s cizím klíčem a firma B se nespojí s A', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $second = Companies::user();
    Companies::addMember(Companies::find($company), $second, 'member');
    [$other] = Companies::two();
    Companies::addMember($other, $user);
    classifiedSync($company, $user->id);
    classifiedSync($company, $second->id);
    classifiedSync($other->id, $user->id);
    $hash = classifiedHash($company, $user->id);
    // Cizí hash pod klíčem kolegy nic neoznačí. Nikdy se nehledá stejný otisk u jiných lidí.
    classifiedPrivate($company, $second->id, $hash);
    classifiedPrivate($other->id, $user->id, $hash);
    expect(classifyContact($company)['classification'])->toBe('work')
        ->and(classifyContact($other->id)['classification'])->toBe('work');
    classifiedPrivate($company, $user->id, $hash);
    expect(classifyContact($company)['classification'])->toBe('private')
        ->and(classifyContact($other->id)['classification'])->toBe('work');
});

it('otázky jsou oddělené po členech, cizí firma a cizí člověk jsou 404', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ['token' => $secondToken, 'user' => $second] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($company), $second, 'member');
    classifiedSync($company, $user->id);
    classifiedSync($company, $second->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    $person = classifiedPerson($company);
    classifyContact($company);
    $this->withToken($secondToken)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => []]);
    $this->withToken($secondToken)->putJson("/api/companies/{$company}/contacts/questions/{$person}", ['use_for_work' => true], IdempotencyKey::header())->assertUnprocessable();
    $seen = CompanyContext::run($company, fn () => UserContext::run($second->id, fn () => [DB::table('contact_privacy')->count(), DB::table('contact_questions')->count()]));
    expect($seen)->toBe([0, 0]);
    [$other] = Companies::two();
    $foreignPerson = classifiedPerson($other->id);
    $this->withToken($token)->getJson("/api/companies/{$other->id}/contacts/questions")->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$other->id}/contacts/privacy", ['hmac' => str_repeat('a', 64), 'private' => true], IdempotencyKey::header())->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$company}/contacts/questions/{$foreignPerson}", ['use_for_work' => true], IdempotencyKey::header())->assertNotFound();
});

it('odebrání přístupu smaže ruční hashe a otázky, výmaz člověka zachová jiné soukromé kontakty', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    $hash = classifiedHash($company, $user->id);
    $otherHash = classifiedHash($company, $user->id, '+420777123457');
    classifiedPrivate($company, $user->id, $hash);
    classifiedPrivate($company, $user->id, $otherHash);
    $person = classifiedPerson($company);
    classifyContact($company);
    app(Actions::class)->run(Actor::system($company), new ErasePersonContacts($person));
    expect(classifyContact($company, '+420777123457')['classification'])->toBe('private');
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => []]);
    $version = $this->withToken($token)->getJson("/api/companies/{$company}/contacts")->json('version');
    $this->withToken($token)->putJson("/api/companies/{$company}/contacts", ['access' => 'none', 'added' => [], 'removed' => [], 'version' => $version], IdempotencyKey::header())->assertOk();
    expect(classifyContact($company, '+420777123457')['classification'])->toBe('unknown');
    $inputs = CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', SetContactPrivacy::class)->pluck('input')->toJson());
    expect($inputs)->not->toContain($hash)->not->toContain($otherHash);
});

it('parťák ani systém nepotvrdí soukromý kontakt, bez souhlasu ho nepotvrdí ani řemeslník', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    UserContext::run($user->id, function () use ($company, $user) {
        $action = new SetContactPrivacy(str_repeat('a', 64), true);
        expect(app(Actions::class)->run(Actor::tradesman($company, $user->id), $action)->data['code'])->toBe('contacts_access_required')
            ->and(app(Actions::class)->run(Actor::assistantFor($company, $user->id), $action)->data['code'])->toBe('confirmation_required')
            ->and(app(Actions::class)->run(Actor::system($company), $action)->data['code'])->toBe('confirmation_required');
    });
});

it('reset synchronizace zachová výslovné soukromí a obě nové tabulky vynucují RLS', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    $this->withToken($token)->putJson("/api/companies/{$company}/contacts", ['access' => 'all', 'added' => [], 'removed' => [], 'version' => 2, 'reset' => true], IdempotencyKey::header())->assertOk();
    expect(classifyContact($company)['classification'])->toBe('private');
    $policies = DB::select("select relname, relrowsecurity, relforcerowsecurity from pg_class where relname in ('contact_privacy', 'contact_questions')");
    expect($policies)->toHaveCount(2);
    foreach ($policies as $policy) {
        expect($policy->relrowsecurity)->toBeTrue()->and($policy->relforcerowsecurity)->toBeTrue();
    }
});

it('výmaz člověka bez kontaktů nepotřebuje nakonfigurované hlavní tajemství', function () {
    ['company' => $company] = CompanyDetailsApi::owner($this);
    $person = classifiedPerson($company);
    config(['contacts.master_secret' => null]);
    expect(app(Actions::class)->run(Actor::system($company), new ErasePersonContacts($person))->ok())->toBeTrue();
});
