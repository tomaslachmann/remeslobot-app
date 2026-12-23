<?php

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactsGrant;
use Tests\Support\Http\IdempotencyKey;

/*
 * Serverová pojistka synchronizace kontaktů (#1636): otisky přijme jen od člena, který přístup ke kontaktům povolil,
 * i když se klient sám nezeptá. Telefon si přístup ověřuje také (#238).
 */

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->member = $user;
    $this->user = $user->id;
    $this->url = "/api/companies/{$this->company}/contacts";
    // Poctivá verze ze serveru: odmítnutí nesmí stát jen na zastaralé verzi.
    $this->sync = function (string $access = 'all', ?string $company = null): TestResponse {
        $url = $company === null ? $this->url : "/api/companies/{$company}/contacts";
        $version = $this->withToken($this->token)->getJson($url)->assertOk()->json('version');
        $added = $access === 'none' ? [] : [str_repeat('a', 64)];

        return $this->withToken($this->token)->putJson($url, ['access' => $access, 'added' => $added, 'removed' => [], 'version' => $version, 'reset' => true], IdempotencyKey::header());
    };
    $this->stored = fn (?string $company = null): array => CompanyContext::run($company ?? $this->company, fn () => UserContext::run($this->user, fn () => [
        'hashes' => Contacts::hashes($this->user)->count(),
        'access' => Contacts::state($this->user)->value('access'),
    ]));
});

it('bez uděleného přístupu server kontakty nepřijme a nic nezapíše', function (Closure $before, string $state, string $access) {
    $before->call($this);
    expect(CompanyContext::run($this->company, fn () => AccessGrants::state('contacts', $this->user)['state']))->toBe($state);
    $stored = ($this->stored)();

    ($this->sync)($access)->assertUnprocessable()->assertJsonPath('code', 'contacts_access_required');

    expect(($this->stored)())->toBe($stored)->and($stored['hashes'])->toBe(0);
})->with([
    'nenabídnutý' => [fn () => null, 'none'],
    'nabídnutý' => [fn () => app(Actions::class)->run(Actor::assistant($this->company), new OfferAccess('contacts', $this->user)), 'offered'],
    '„Teď ne“' => [fn () => app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new DeclineAccess('contacts')), 'declined'],
    'odebraný' => [function () {
        ContactsGrant::give($this->company, $this->user);
        ($this->sync)()->assertOk();
        app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new RevokeAccess('contacts'));
    }, 'revoked'],
])->with(['všechny' => 'all', 'jen vybrané' => 'limited']);

it('po novém povolení server kontakty zase přijme', function () {
    ContactsGrant::give($this->company, $this->user);
    app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new RevokeAccess('contacts'));
    ($this->sync)()->assertUnprocessable();

    ContactsGrant::give($this->company, $this->user);

    ($this->sync)()->assertOk();
    expect(($this->stored)())->toBe(['hashes' => 1, 'access' => 'all']);
});

it('hlášení, že telefon kontakty nedává, projde i bez uděleného přístupu: jen maže', function () {
    ($this->sync)('none')->assertOk()->assertJsonPath('access', 'none');

    expect(($this->stored)())->toBe(['hashes' => 0, 'access' => 'none']);
});

it('přístup kolegy ani přístup téhož člena v jiné firmě se nepočítá', function () {
    $colleague = Companies::user();
    Companies::addMember(Companies::find($this->company), $colleague);
    [$other] = Companies::two();
    Companies::addMember($other, $this->member);
    ContactsGrant::give($this->company, $colleague->id);
    ContactsGrant::give($other->id, $this->user);

    ($this->sync)()->assertUnprocessable()->assertJsonPath('code', 'contacts_access_required');
    ($this->sync)('all', $other->id)->assertOk();

    expect(($this->stored)()['hashes'])->toBe(0)->and(($this->stored)($other->id)['hashes'])->toBe(1);
});
