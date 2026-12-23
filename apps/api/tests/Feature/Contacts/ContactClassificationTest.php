<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Http\IdempotencyKey;

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

/**
 * Rozlišení čísla ve firmě podle kontaktů všech jejích členů (zakladatel 23. 12. 2026); koho se Bára zeptá na číslo
 * z kontaktů, ověřuje {@see askedAbout()}.
 */
function classifyContact(string $company, string $number = '777 123 456'): array
{
    return array_diff_key(CompanyContext::run($company, fn () => app(ContactClassifier::class)->resolve($number)), ['ask' => null, 'number' => null]);
}

/** Člen, kterého se má Bára zeptat, jestli je číslo z jeho kontaktů zákazník. */
function askedAbout(string $company): ?string
{
    return CompanyContext::run($company, fn () => app(ContactClassifier::class)->resolve('777 123 456')['ask']);
}

function classifiedHash(string $company, string $user, string $number = '+420777123456'): string
{
    return CompanyContext::run($company, fn () => app(ContactKeys::class)->hash($user, $number));
}

function classifiedSync(string $company, string $user, string $access = 'all', array $hashes = []): void
{
    ContactQuestions::grantAccess($company, $user);
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SyncContacts($access, $hashes, [], 0)));
}

function classifiedPrivate(string $company, string $user, string $hash): void
{
    UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SetContactPrivacy($hash, true)));
}

/** @return list<string> */
function classifiedMarks(string $company, string $user): array
{
    return CompanyContext::run($company, fn () => UserContext::run($user, fn () => DB::table('contact_privacy')->pluck('hmac')->all()));
}

function classifiedInputs(string $company, string $type): string
{
    return CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', $type)->pluck('input')->toJson());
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

it('číslo z kontaktů bez člověka je soukromé i bez označení; označení a jeho zrušení na tom nic nezmění (zakladatel 22. 12. 2026)', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $hash = classifiedHash($company, $user->id);
    classifiedSync($company, $user->id, hashes: [$hash]);
    expect(classifyContact($company))->toBe(['classification' => 'private', 'questions' => []]);
    $body = ['hmac' => $hash, 'private' => true];
    $headers = IdempotencyKey::header();
    $url = "/api/companies/{$company}/contacts/privacy";
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk()->assertJsonPath('private', true);
    $this->withToken($token)->putJson($url, $body, $headers)->assertOk();
    expect(classifyContact($company, '+420 777 123 456'))->toBe(['classification' => 'private', 'questions' => []]);
    $this->withToken($token)->putJson($url, ['hmac' => $hash, 'private' => false], IdempotencyKey::header())->assertOk();
    expect(classifyContact($company)['classification'])->toBe('private');
});

it('číslo z kontaktů u člověka ve firmě je pracovní a otázku nevyvolá; při omezeném přístupu je soukromé jen vybrané číslo', function (bool $customer) {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id, 'limited', [classifiedHash($company, $user->id), classifiedHash($company, $user->id, '+420777123457')]);
    classifiedPerson($company, $customer);

    expect(classifyContact($company))->toBe(['classification' => 'work', 'questions' => []])
        ->and(classifyContact($company, '+420777123457')['classification'])->toBe('private')
        ->and(classifyContact($company, '+420777123458')['classification'])->toBe('unknown');
})->with(['zákazník' => true, 'bez role zákazníka' => false]);

it('neznámé číslo při omezeném a chybějícím přístupu je nevím; při plném přístupu bez shody pracovní', function (string $access, string $expected) {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id, $access);
    expect(classifyContact($company)['classification'])->toBe($expected);
})->with([['limited', 'unknown'], ['none', 'unknown'], ['all', 'work']]);

it('bez souhlasu a bez nastaveného hlavního tajemství vrátí nevím, ne pracovní', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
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

it('výmaz člověka zachová jiné soukromé kontakty a odebrání přístupu ruční označení nesmaže', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    $hash = classifiedHash($company, $user->id);
    $otherHash = classifiedHash($company, $user->id, '+420777123457');
    classifiedPrivate($company, $user->id, $hash);
    classifiedPrivate($company, $user->id, $otherHash);
    $person = classifiedPerson($company);
    classifyContact($company);
    app(Actions::class)->run(Actor::system($company), new ErasePersonContacts($person));
    // Soukromé označení vymazaného člověka zmizelo: zbylý zákazník je pracovní, ne soukromý ani nevím.
    expect(classifiedMarks($company, $user->id))->toBe([$otherHash])
        ->and(classifyContact($company)['classification'])->toBe('work')
        ->and(classifyContact($company, '+420777123457')['classification'])->toBe('private');
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => []]);
    $version = $this->withToken($token)->getJson("/api/companies/{$company}/contacts")->json('version');
    $this->withToken($token)->putJson("/api/companies/{$company}/contacts", ['access' => 'none', 'added' => [], 'removed' => [], 'version' => $version], IdempotencyKey::header())->assertOk();
    // Zakladatel 20. 12. 2026: „Smazat jen otisky z telefonu (Doporučeno)“; ruční označení platí dál (#1634).
    expect(classifyContact($company, '+420777123457')['classification'])->toBe('private');
    expect(classifiedInputs($company, SetContactPrivacy::class))->not->toContain($hash)->not->toContain($otherHash);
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

it('rozhodují kontakty kteréhokoli člena firmy; ptá se člena, který číslo má, z víc nejstaršího', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    [$second, $third] = [Companies::user(), Companies::user()];
    Companies::addMember(Companies::find($company), $second, 'member');
    Companies::addMember(Companies::find($company), $third, 'member');
    CompanyContext::run($company, fn () => app(Actions::class)->run(Actor::system($company), new RunStatement("update memberships set created_at = created_at + interval '1 hour' where user_id = '{$third->id}'")));
    foreach ([$user, $second, $third] as $member) {
        classifiedSync($company, $member->id, hashes: $member === $user ? [] : [classifiedHash($company, $member->id)]);
    }
    expect(classifyContact($company))->toBe(['classification' => 'private', 'questions' => []])
        ->and(askedAbout($company))->toBe($second->id);
    // Kdokoli z firmy číslo označil: je soukromé a nikoho se Bára neptá.
    classifiedPrivate($company, $third->id, classifiedHash($company, $third->id));
    expect(classifyContact($company)['classification'])->toBe('private')->and(askedAbout($company))->toBeNull();
    // Soukromý zákazník: otázku dostane jen člen, který číslo označil.
    $person = classifiedPerson($company);
    expect(classifyContact($company))->toBe(['classification' => 'unknown', 'questions' => [['user_id' => $third->id, 'person_id' => $person]]]);
});

it('pozvaný, který členství ještě nepřijal, rozlišení neovlivní', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    app(Actions::class)->run(Actor::system($company), new AddMember(Companies::user()->id, 'member'));

    expect(classifyContact($company)['classification'])->toBe('work');
});

it('neověřený telefon, který o sobě zákazník uvedl ve výloze, soukromý není, i když je v kontaktech', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id, hashes: [classifiedHash($company, $user->id)]);
    $person = app(Actions::class)->run(Actor::system($company), new CreatePerson('individual'))->data['person_id'];
    app(Actions::class)->run(Actor::system($company), new RecordUnverifiedContact($person, null, ['phone' => '777 123 456']));

    expect(classifyContact($company)['classification'])->toBe('work')->and(askedAbout($company))->toBeNull();
});

it('pravidla rozlišení se vzájemně vylučují pro každou kombinaci faktů', function () {
    $rules = app(ContactClassifier::class)->all();
    foreach ([false, true] as $private) {
        foreach ([false, true] as $unresolved) {
            foreach ([false, true] as $known) {
                foreach ([false, true] as $incomplete) {
                    $facts = ['private' => $private, 'unresolved' => $unresolved, 'known' => $known, 'incomplete' => $incomplete];
                    expect(array_filter($rules, fn ($rule) => $rule->accepts($facts)))->toHaveCount(1);
                }
            }
        }
    }
});

it('otázka neposune verzi synchronizace, vstup nabídnutí neprozradí člověka a druhá odpověď se odmítne', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    $person = classifiedPerson($company);
    $state = "/api/companies/{$company}/contacts";
    $version = $this->withToken($token)->getJson($state)->json('version');
    expect(classifyContact($company)['questions'])->toHaveCount(1)
        ->and($this->withToken($token)->getJson($state)->json('version'))->toBe($version)
        ->and(classifiedInputs($company, ResolveContactConflict::class))->not->toContain($person)->not->toContain($user->id);
    $url = "/api/companies/{$company}/contacts/questions/{$person}";
    $this->withToken($token)->putJson($url, ['use_for_work' => true], IdempotencyKey::header())->assertOk();
    $this->withToken($token)->putJson($url, ['use_for_work' => false], IdempotencyKey::header())->assertUnprocessable()->assertJsonPath('code', 'question_not_pending');
    expect($this->withToken($token)->getJson($state)->json('version'))->toBe($version);
    $this->withToken($token)->putJson($state, ['access' => 'none', 'added' => [], 'removed' => [], 'version' => $version], IdempotencyKey::header())->assertOk();
    expect(classifiedInputs($company, ResolveContactConflict::class))->not->toContain($person);
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts/questions")->assertExactJson(['questions' => []]);
});

it('serverové rozlišení odmítne uživatelský kontext, systém za řemeslníka neodpoví a nabídnutí nenechá vstup', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $person = classifiedPerson($company);
    expect(fn () => CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => app(ContactClassifier::class)->resolve('777 123 456'))))
        ->toThrow(LogicException::class);
    // Chybné volání je chyba v kódu: nezapíše se nic, ani záznam se vstupem.
    expect(fn () => app(Actions::class)->run(Actor::system($company), new ResolveContactConflict($user->id, $person, true)))->toThrow(LogicException::class);
    // Vlastník mezitím nebyl aktivní člen: otázka nevznikne a vstup nabídnutí je prázdný.
    $outsider = Companies::user();
    $offer = app(Actions::class)->run(Actor::system($company), new ResolveContactConflict($outsider->id, $person));
    expect($offer->data)->toBe(['asked' => false])
        ->and(classifiedInputs($company, ResolveContactConflict::class))->not->toContain($person)->not->toContain($outsider->id);
});

it('zrušení označení smaže čekající otázku, jiné označené číslo člověka ji udrží', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    $first = classifiedHash($company, $user->id);
    $second = classifiedHash($company, $user->id, '+420777123457');
    classifiedPrivate($company, $user->id, $first);
    classifiedPrivate($company, $user->id, $second);
    $person = classifiedPerson($company);
    app(Actions::class)->run(Actor::system($company), new AddPersonIdentifier($person, 'phone', '+420777123457'));
    classifyContact($company);
    $url = "/api/companies/{$company}/contacts/privacy";
    $questions = "/api/companies/{$company}/contacts/questions";
    $this->withToken($token)->putJson($url, ['hmac' => $first, 'private' => false], IdempotencyKey::header())->assertOk();
    $this->withToken($token)->getJson($questions)->assertExactJson(['questions' => [['person_id' => $person]]]);
    $this->withToken($token)->putJson($url, ['hmac' => $second, 'private' => false], IdempotencyKey::header())->assertOk();
    $this->withToken($token)->getJson($questions)->assertExactJson(['questions' => []]);
});

it('odebrání přístupu otázky člena k ručně označeným číslům nesmaže', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    classifiedPerson($company);
    expect(classifyContact($company)['questions'])->toHaveCount(1);
    $version = $this->withToken($token)->getJson("/api/companies/{$company}/contacts")->json('version');
    $this->withToken($token)->putJson("/api/companies/{$company}/contacts", ['access' => 'none', 'added' => [], 'removed' => [], 'version' => $version], IdempotencyKey::header())->assertOk();
    $left = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => DB::table('contact_questions')->count()));
    expect($left)->toBe(1);
});

it('odebrání přístupu ke kontaktům smaže otisky z telefonu, soukromá označení zůstanou (zakladatel 20. 12. 2026)', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $hash = classifiedHash($company, $user->id);
    classifiedSync($company, $user->id, hashes: [$hash]);
    classifiedPrivate($company, $user->id, $hash);
    expect(classifiedMarks($company, $user->id))->toBe([$hash]);

    $version = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => (int) Contacts::state($user->id)->value('version')));
    $none = UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company, $user->id), new SyncContacts('none', [], [], $version)));

    $hashes = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => Contacts::hashes($user->id)->count()));
    expect($none->ok())->toBeTrue()->and(classifiedMarks($company, $user->id))->toBe([$hash])->and($hashes)->toBe(0)
        ->and(classifyContact($company)['classification'])->toBe('private');
});

it('odpověď řemeslníka bez hodnoty odmítne a otázka dál čeká', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    classifiedSync($company, $user->id);
    classifiedPrivate($company, $user->id, classifiedHash($company, $user->id));
    $person = classifiedPerson($company);
    expect(classifyContact($company)['questions'])->toBe([['user_id' => $user->id, 'person_id' => $person]]);

    $answer = UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company, $user->id), new ResolveContactConflict($user->id, $person)));
    $pending = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => Contacts::questions($user->id)->where('person_id', $person)->whereNull('use_for_work')->count()));

    expect($answer->outcome)->toBe(Outcome::Rejected)->and($answer->data['code'])->toBe('answer_required')
        ->and($pending)->toBe(1);
});
