<?php

use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Calendar\Entries\BusyTime\BusyTimeEntries;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Calendar\MemberCalendarRows;
use Tests\Support\Companies;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\Http\IdempotencyKey;

/*
 * Přístupy (#77): záznam a operace nabídnout, udělit, odmítnout („Teď ne“), odebrat přes HTTP šev
 * mobilu a přes akce, které použije parťák (#1634). Tabulka chování ticketu řádek po řádku.
 */

function accessRun(string $company, string $user, Actor $actor, Action $action): Result
{
    return UserContext::run($user, fn () => app(Actions::class)->run($actor, $action));
}

function accessOffer(string $company, string $user, string $kind): Result
{
    // Porada parťáka jedná sama za sebe, ne za uživatele (Hlídač, ADR 0044).
    return accessRun($company, $user, Actor::assistant($company), new OfferAccess($kind, $user));
}

/** @return array<string, mixed> */
function accessGrantRow(string $company, string $kind): array
{
    return (array) CompanyContext::run($company, fn () => DB::table('access_grants')->where('kind', $kind)->first());
}

it('bez záznamu jsou všechny druhy pilotu ve stavu none, oznámení první', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->getJson("/api/companies/{$company}/access-grants")->assertOk()->assertExactJson(['grants' => [
        ['kind' => 'notifications', 'state' => 'none', 'snoozed_until' => null, 'scope' => 'member'],
        ['kind' => 'calendar', 'state' => 'none', 'snoozed_until' => null, 'scope' => 'member'],
        ['kind' => 'contacts', 'state' => 'none', 'snoozed_until' => null, 'scope' => 'member'],
        ['kind' => 'call_forwarding', 'state' => 'none', 'snoozed_until' => null, 'scope' => 'company'],
    ]]);
});

it('nabídka založí záznam „nabídnuto“, povolení ho udělí a udělený přístup se znovu nenabídne', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);

    expect(accessOffer($company, $user->id, 'calendar')->data)->toBe(['kind' => 'calendar', 'state' => 'offered', 'snoozed_until' => null])
        ->and(accessOffer($company, $user->id, 'calendar')->data['state'])->toBe('offered');
    $url = "/api/companies/{$company}/access-grants/calendar/grant";
    $headers = IdempotencyKey::header();
    $this->withToken($token)->putJson($url, [], $headers)->assertOk()->assertExactJson(['kind' => 'calendar', 'state' => 'granted', 'snoozed_until' => null]);
    $this->withToken($token)->putJson($url, [], $headers)->assertOk()->assertJsonPath('state', 'granted');

    $again = accessOffer($company, $user->id, 'calendar');
    expect($again->ok())->toBeFalse()
        ->and($again->rejectionCode('rejected'))->toBe(OfferAccess::ALREADY_GRANTED)
        ->and(accessGrantRow($company, 'calendar'))->toMatchArray(['state' => 'granted', 'user_id' => $user->id]);
});

it('„Teď ne“ odloží přístup o 14 dní: před nimi se parťák nezeptá, po nich ano', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    accessOffer($company, $user->id, 'contacts');
    $this->freezeTime();

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/decline", [], IdempotencyKey::header())->assertOk()
        ->assertExactJson(['kind' => 'contacts', 'state' => 'declined', 'snoozed_until' => now()->addDays(14)->utc()->toIso8601ZuluString()]);

    $this->travel(10)->days();
    $snoozed = accessOffer($company, $user->id, 'contacts');
    expect($snoozed->rejectionCode('rejected'))->toBe(OfferAccess::SNOOZED)
        ->and(accessGrantRow($company, 'contacts')['state'])->toBe('declined');

    $this->travel(5)->days();
    expect(accessOffer($company, $user->id, 'contacts')->data)->toBe(['kind' => 'contacts', 'state' => 'offered', 'snoozed_until' => null]);
});

it('udělený přístup se „Teď ne“ nevypne, jen odebráním', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/decline", [], IdempotencyKey::header())
        ->assertUnprocessable()->assertJsonPath('code', OfferAccess::ALREADY_GRANTED);
});

it('odebrání přístupu ke kontaktům ho označí „odebráno“ a smaže hashe; telefon pak musí poslat seznam znovu', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/grant", [], IdempotencyKey::header())->assertOk();
    accessRun($company, $user->id, Actor::tradesman($company, $user->id), new SyncContacts('all', [str_repeat('a', 64), str_repeat('b', 64)], [], 0));
    $this->freezeTime();

    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/contacts", [], IdempotencyKey::header())->assertOk()
        ->assertExactJson(['kind' => 'contacts', 'state' => 'revoked', 'snoozed_until' => now()->addDays(14)->utc()->toIso8601ZuluString()]);

    $contacts = CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => [
        'hashes' => DB::table('contact_hashes')->count(),
        'sync' => (array) DB::table('contact_syncs')->first(['access', 'version']),
    ]));
    expect($contacts)->toBe(['hashes' => 0, 'sync' => ['access' => 'none', 'version' => 2]]);
    $this->withToken($token)->getJson("/api/companies/{$company}/contacts")->assertExactJson(['access' => 'none', 'version' => 2, 'phone_region' => 'CZ']);
});

it('odebrání během synchronizace: dávka s verzí přečtenou před odebráním dostane 409 a nic nenahraje, ani první', function (bool $syncedBefore) {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $access = "/api/companies/{$company}/access-grants/contacts";
    $url = "/api/companies/{$company}/contacts";
    $batch = fn (int $version) => ['access' => 'all', 'added' => [str_repeat('a', 64)], 'removed' => [], 'version' => $version];
    $this->withToken($token)->putJson("{$access}/grant", [], IdempotencyKey::header())->assertOk();
    if ($syncedBefore) {
        $this->withToken($token)->putJson($url, $batch(0), IdempotencyKey::header())->assertOk();
    }
    $read = $this->withToken($token)->getJson($url)->json('version');

    $this->withToken($token)->deleteJson($access, [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->putJson($url, $batch($read), IdempotencyKey::header())->assertConflict();
    expect(CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => DB::table('contact_hashes')->count())))->toBe(0)
        ->and(CompanyContext::run($company, fn () => DB::table('action_invocations')->where('command_type', SyncContacts::class)->pluck('input')->toJson()))->not->toContain(str_repeat('a', 64));
})->with(['první synchronizace' => false, 'další synchronizace' => true]);

it('odebrání přístupu ke kontaktům z Účtu smaže jen otisky z telefonu, ruční označení soukromého čísla zůstane a dál působí', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ManualPrivateMarks::mark($company, $user->id, '+420602999888');
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/grant", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/contacts", [], IdempotencyKey::header())->assertOk()->assertJsonPath('state', 'revoked');

    // Zakladatel 20. 12. 2026: „Smazat jen otisky z telefonu (Doporučeno)“; zpráva z označeného čísla nezaloží rozhovor.
    expect(ManualPrivateMarks::left($company, $user->id))->toBe(['hashes' => 0, 'marks' => 1])
        ->and(ManualPrivateMarks::screenedBy($company, '+420602999888'))->toBe('private_contact');
});

it('odebrání kalendáře smaže obsazené časy z vnějšího kalendáře, zápis z věty řemeslníka zůstane', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    [$model, $membership] = CompanyContext::run($company, fn () => [Company::current(), Membership::activeFor($user->id)?->id]);
    foreach (['external_calendar', BusyTimeEntries::SAID] as $index => $source) {
        MemberCalendarRows::insert($model, (string) $membership, 'busy_times', ['source' => $source,
            'during' => sprintf('[2027-03-0%d 08:00Z,2027-03-0%d 10:00Z)', $index + 1, $index + 1), 'created_at' => now(), 'updated_at' => now()]);
    }
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/calendar", [], IdempotencyKey::header())->assertOk()->assertJsonPath('state', 'revoked');

    expect(CompanyContext::run($company, fn () => DB::table('busy_times')->pluck('source')->all()))->toBe([BusyTimeEntries::SAID]);
});

it('odebrání neuděleného přístupu stav nemění, ať „Teď ne“ neztratí odložení', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/decline", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/contacts", [], IdempotencyKey::header())->assertOk()
        ->assertJsonPath('state', 'declined');
    expect(accessOffer($company, $user->id, 'contacts')->rejectionCode('rejected'))->toBe(OfferAccess::SNOOZED);
});

it('přesměrování hovorů patří firmě, přístupy telefonu členovi, který je dal', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/call_forwarding/grant", [], IdempotencyKey::header())->assertOk();
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/notifications/grant", [], IdempotencyKey::header())->assertOk();

    expect(accessGrantRow($company, 'call_forwarding')['user_id'])->toBeNull()
        ->and(accessGrantRow($company, 'notifications')['user_id'])->toBe($user->id);
});

it('udělit smí jen člověk sám; udělení parťák za něj jen navrhne kartou, odebrání a „Teď ne“ smí sám (zakladatel 20. 12. 2026)', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $assistant = Actor::assistantFor($company, $user->id);

    $grant = accessRun($company, $user->id, $assistant, new GrantAccess('calendar'));
    expect($grant->ok())->toBeFalse()
        ->and($grant->rejectionCode('rejected'))->toBe(GrantAccess::PERSON_ONLY)
        ->and(accessGrantRow($company, 'calendar'))->toBe([])
        ->and(accessRun($company, $user->id, $assistant, new DeclineAccess('calendar'))->data['state'])->toBe('declined');
    $verdicts = array_map(fn (string $type) => app(RiskPolicy::class)->decideFor($assistant, $type, [])->verdict, [GrantAccess::class, RevokeAccess::class, DeclineAccess::class]);
    expect($verdicts)->toBe([Verdict::Propose, Verdict::Execute, Verdict::Execute]);
});

it('parťák sám za sebe ani systém o přístupu nerozhodnou', function (Closure $actor) {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);

    foreach ([new DeclineAccess('calendar'), new RevokeAccess('calendar'), new GrantAccess('calendar')] as $action) {
        expect(accessRun($company, $user->id, $actor($company), $action)->ok())->toBeFalse();
    }
    expect(accessGrantRow($company, 'calendar'))->toBe([]);
})->with([
    'parťák bez uživatele' => [fn (string $company) => Actor::assistant($company)],
    'systém' => [fn (string $company) => Actor::system($company)],
]);

it('nabídnout jde jen uživateli firmy a jen známý druh', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ['user' => $stranger] = CompanyDetailsApi::owner($this);

    $unknown = accessOffer($company, $user->id, 'mailbox');
    expect($unknown->rejectionCode('rejected'))->toBe('unknown_access_kind')
        ->and($unknown->reason)->toBe('Takový přístup neznám.')
        ->and(accessRun($company, $user->id, Actor::assistant($company), new OfferAccess('calendar', $stranger->id))->rejectionCode('rejected'))->toBe(OfferAccess::NOT_A_MEMBER);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/mailbox/grant", [], IdempotencyKey::header())
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_access_kind');
});

it('cizí firma je 404 a do záznamu jiné firmy se nedostane', function () {
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);
    accessOffer($company, $user->id, 'calendar');

    $this->withToken($otherToken)->getJson("/api/companies/{$company}/access-grants")->assertNotFound();
    $this->withToken($otherToken)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertNotFound();
    $this->withToken($otherToken)->deleteJson("/api/companies/{$company}/access-grants/calendar", [], IdempotencyKey::header())->assertNotFound();

    expect(accessGrantRow($company, 'calendar')['state'])->toBe('offered')
        ->and(accessGrantRow($other, 'calendar'))->toBe([])
        ->and(CompanyContext::run($other, fn () => DB::table('access_grants')->count()))->toBe(0);
});

it('po odebrání se Bára na přístup 14 dní neptá, pak ho smí nabídnout znovu', function () {
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk();
    $this->freezeTime();
    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/calendar", [], IdempotencyKey::header())->assertOk();

    $this->travel(10)->days();
    $quiet = accessOffer($company, $user->id, 'calendar');
    expect($quiet->rejectionCode('rejected'))->toBe(OfferAccess::SNOOZED)
        ->and($quiet->reason)->toBe('Na tenhle přístup se zatím nemám ptát.')
        ->and(accessGrantRow($company, 'calendar')['state'])->toBe('revoked');

    $this->travel(5)->days();
    expect(accessOffer($company, $user->id, 'calendar')->data)->toBe(['kind' => 'calendar', 'state' => 'offered', 'snoozed_until' => null]);
});

it('řemeslník si odebraný přístup zapne sám i během klidu', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk();
    $this->withToken($token)->deleteJson("/api/companies/{$company}/access-grants/calendar", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/calendar/grant", [], IdempotencyKey::header())->assertOk()
        ->assertExactJson(['kind' => 'calendar', 'state' => 'granted', 'snoozed_until' => null]);
});

it('udělení po „Teď ne“ zruší odložení', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/decline", [], IdempotencyKey::header())->assertOk();

    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/grant", [], IdempotencyKey::header())->assertOk()
        ->assertExactJson(['kind' => 'contacts', 'state' => 'granted', 'snoozed_until' => null]);
    expect(accessGrantRow($company, 'contacts')['snoozed_until'])->toBeNull();
});

it('odebrání kartou mimo uživatelský kontext smaže kontakty držitele', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $tradesman = Actor::tradesman($company, $user->id);
    accessRun($company, $user->id, $tradesman, new GrantAccess('contacts'));
    accessRun($company, $user->id, $tradesman, new SyncContacts('all', [str_repeat('a', 64)], [], 0));

    // Schválená karta běží jako řemeslník bez uživatelského kontextu požadavku.
    expect(app(Actions::class)->run($tradesman, new RevokeAccess('contacts'))->data['state'])->toBe('revoked')
        ->and(CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => DB::table('contact_hashes')->count())))->toBe(0);
});

it('jiný člen téže firmy nevidí ani neodebere přístupy telefonu člena, přesměrování sdílí', function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($this);
    ['token' => $otherToken, 'user' => $other] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($company), $other);
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/contacts/grant", [], IdempotencyKey::header())->assertOk();
    accessRun($company, $user->id, Actor::tradesman($company, $user->id), new SyncContacts('all', [str_repeat('a', 64)], [], 0));
    $this->withToken($token)->putJson("/api/companies/{$company}/access-grants/call_forwarding/grant", [], IdempotencyKey::header())->assertOk();

    $grants = $this->withToken($otherToken)->getJson("/api/companies/{$company}/access-grants")->assertOk()->json('grants');
    expect(array_column($grants, 'state', 'kind'))->toMatchArray(['contacts' => 'none', 'call_forwarding' => 'granted']);
    $this->withToken($otherToken)->deleteJson("/api/companies/{$company}/access-grants/contacts", [], IdempotencyKey::header())->assertOk()
        ->assertJsonPath('state', 'none');

    expect(accessGrantRow($company, 'contacts')['state'])->toBe('granted')
        ->and(CompanyContext::run($company, fn () => UserContext::run($user->id, fn () => DB::table('contact_hashes')->count())))->toBe(1);
});
