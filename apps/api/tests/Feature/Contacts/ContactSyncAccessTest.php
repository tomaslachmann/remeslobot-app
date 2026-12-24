<?php

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;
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
    $this->sync = function (string $access = 'all', ?string $company = null, ?array $headers = null): TestResponse {
        $url = $company === null ? $this->url : "/api/companies/{$company}/contacts";
        $version = $this->withToken($this->token)->getJson($url)->assertOk()->json('version');
        $added = $access === 'none' ? [] : [str_repeat('a', 64)];

        return $this->withToken($this->token)->putJson($url, ['access' => $access, 'added' => $added, 'removed' => [], 'version' => $version, 'reset' => true], $headers ?? IdempotencyKey::header());
    };
    $this->inputs = fn (): string => CompanyContext::run($this->company, fn () => DB::table('action_invocations')->where('command_type', SyncContacts::class)->pluck('input')->toJson());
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

    // Ani záznam příkazu si odmítnuté otisky nenechá (ADR 0040).
    expect(($this->stored)())->toBe($stored)->and($stored['hashes'])->toBe(0)
        ->and(($this->inputs)())->not->toContain(str_repeat('a', 64));
})->with([
    'nenabídnutý' => [fn () => null, 'none'],
    'nabídnutý' => [fn () => app(Actions::class)->run(Actor::assistant($this->company), new OfferAccess('contacts', $this->user)), 'offered'],
    '„Teď ne“' => [fn () => app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new DeclineAccess('contacts')), 'declined'],
    'odebraný' => [function () {
        ContactQuestions::grantAccess($this->company, $this->user);
        ($this->sync)()->assertOk();
        app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new RevokeAccess('contacts'));
    }, 'revoked'],
])->with(['všechny' => 'all', 'jen vybrané' => 'limited']);

it('po novém povolení server kontakty zase přijme', function () {
    ContactQuestions::grantAccess($this->company, $this->user);
    app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new RevokeAccess('contacts'));
    ($this->sync)()->assertUnprocessable();

    ContactQuestions::grantAccess($this->company, $this->user);

    ($this->sync)()->assertOk();
    expect(($this->stored)())->toBe(['hashes' => 1, 'access' => 'all']);
});

it('odmítnutou dávku jde se stejným klíčem zopakovat a po povolení projde', function () {
    $headers = IdempotencyKey::header();
    ($this->sync)(headers: $headers)->assertUnprocessable();
    ($this->sync)(headers: $headers)->assertUnprocessable()->assertJsonPath('code', 'contacts_access_required');
    ContactQuestions::grantAccess($this->company, $this->user);

    ($this->sync)(headers: $headers)->assertOk();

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
    ContactQuestions::grantAccess($this->company, $colleague->id);
    ContactQuestions::grantAccess($other->id, $this->user);

    ($this->sync)()->assertUnprocessable()->assertJsonPath('code', 'contacts_access_required');
    ($this->sync)('all', $other->id)->assertOk();

    expect(($this->stored)()['hashes'])->toBe(0)->and(($this->stored)($other->id)['hashes'])->toBe(1);
});

it('odmítnuté ruční označení nenechá otisk v záznamu příkazu a po synchronizaci ho jde se stejným klíčem zopakovat', function () {
    ($this->sync)('none')->assertOk();
    $hash = str_repeat('b', 64);
    $headers = IdempotencyKey::header();
    $mark = fn (): TestResponse => $this->withToken($this->token)->putJson("{$this->url}/privacy", ['hmac' => $hash, 'private' => true], $headers);

    $mark()->assertUnprocessable()->assertJsonPath('code', 'contacts_access_required');

    $inputs = CompanyContext::run($this->company, fn () => DB::table('action_invocations')->where('command_type', SetContactPrivacy::class)->pluck('input'));
    expect($inputs)->toHaveCount(1)->and($inputs->first())->not->toContain($hash);

    ContactQuestions::grantAccess($this->company, $this->user);
    ($this->sync)()->assertOk();

    $mark()->assertOk()->assertJsonPath('private', true);
});
