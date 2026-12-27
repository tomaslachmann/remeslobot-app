<?php

use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RegisterDevice;
use App\Domain\Users\Devices\AnnounceNewDevice;
use App\Domain\Users\Devices\NewDeviceEmail;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Push\NotificationsGrant;
use Tests\Support\Users\SignIns;

/*
 * Oznámení o novém zařízení (#515): když přibude zařízení vedle jiných, uživatel dostane oznámení do
 * svého rozhovoru a push na ostatní zařízení (port PushDevices, falešná brána); nové zařízení push
 * nedostane. První zařízení ani nové přihlášení na známém zařízení se neoznamují.
 *
 * E-mail o novém zařízení (#244): totéž přihlášení pošle na e-mail účtu jeden systémový e-mail s věcným předmětem;
 * opakování jobu, známé zařízení ani první zařízení druhý nepošlou, uživatel bez e-mailu žádný nedostane.
 */

const NEW_DEVICE_EMAIL_TEXT = "Ahoj,\n\nk tvému účtu v Remeslobotovi se přihlásilo nové zařízení (Android).\n\nJestli jsi to ty, nemusíš dělat nic. Jestli o něm nevíš, otevři aplikaci a v Účtu v části Zařízení ho odhlas.";

/** @return list<array{to: string, from: string, subject: string, text: string, company: string|null}> e-maily o novém zařízení (falešný ovladač) */
function deviceEmails(): array
{
    return array_values(array_map(
        fn (EmailMessage $email) => ['to' => $email->to, 'from' => $email->from, 'subject' => $email->subject, 'text' => $email->text, 'company' => $email->companyId],
        array_filter(app(FakeEmailSender::class)->sent(), fn (EmailMessage $email) => $email->subject === 'Nové zařízení u tvého účtu'),
    ));
}

const NEW_DEVICE_TEXT = 'K tvému účtu se přihlásilo nové zařízení (Android). Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.';

/** @return list<array{type: string, subject_type: string, subject_id: string, payload: array<string, mixed>}> */
function deviceNotices(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => Proposal::query()->orderBy('created_at')->get()
        ->filter(fn (Proposal $proposal) => $proposal->type === 'notice' && $proposal->subject_type === 'conversation')
        ->map(fn (Proposal $proposal) => ['type' => $proposal->type, 'subject_type' => $proposal->subject_type, 'subject_id' => $proposal->subject_id, 'payload' => $proposal->payload])
        ->values()->all());
}

beforeEach(function () {
    $this->ios = new FakePushGateway('ios');
    $this->android = new FakePushGateway('android');
    app()->instance(PushGateways::class, new PushGateways([$this->ios, $this->android]));
    $this->phone = SignIns::freshPhone();
    $this->phoneA = SignIns::device();
    $this->tokenA = (string) SignIns::phone($this, $this->phone, device: $this->phoneA)->assertCreated()->json('token');
    $this->userId = (string) app(AccessTokens::class)->userId($this->tokenA);
    $this->companyId = (string) $this->withToken($this->tokenA)->getJson('/api/me')->json('companies.0.id');
    $this->withToken($this->tokenA)->putJson("/api/devices/{$this->phoneA['id']}", ['platform' => 'ios', 'push_token' => 'apns-a'], IdempotencyKey::header())->assertOk();
    NotificationsGrant::give($this->companyId, $this->userId);
});

it('první zařízení se neoznamuje', function () {
    expect(deviceNotices($this->companyId))->toBe([])
        ->and($this->ios->sent)->toBe([]);
});

it('nové zařízení oznámí do rozhovoru uživatele a pushem na ostatní zařízení', function () {
    SignIns::phone($this, $this->phone, [], SignIns::device('android'))->assertOk();

    expect(deviceNotices($this->companyId))->toBe([[
        'type' => 'notice', 'subject_type' => 'conversation', 'subject_id' => $this->userId, 'payload' => ['text' => NEW_DEVICE_TEXT],
    ]]);
    expect($this->ios->sent)->toHaveCount(1)
        ->and($this->ios->sent[0]['token'])->toBe('apns-a')
        ->and($this->ios->sent[0]['message']->title)->toBe('Nové zařízení')
        ->and($this->ios->sent[0]['message']->body)->toBe(NEW_DEVICE_TEXT)
        ->and($this->ios->sent[0]['message']->category)->toBe('notice')
        ->and($this->ios->sent[0]['message']->actions)->toBe([['id' => 'acknowledge', 'title' => 'Beru na vědomí']])
        ->and($this->android->sent)->toBe([]);
});

it('nové přihlášení na známém zařízení se neoznamuje, ani vedle jiného zařízení', function () {
    $phoneB = SignIns::device('android');
    SignIns::phone($this, $this->phone, [], $phoneB)->assertOk();

    SignIns::phone($this, $this->phone, [], $phoneB)->assertOk();
    SignIns::phone($this, $this->phone, [], $this->phoneA)->assertOk();

    expect(deviceNotices($this->companyId))->toHaveCount(1)
        ->and($this->ios->sent)->toHaveCount(1);
});

it('jediné zařízení po odhlášení se na novém telefonu neoznamuje', function () {
    $this->withToken($this->tokenA)->deleteJson('/api/auth/token')->assertNoContent();

    SignIns::phone($this, $this->phone, [], SignIns::device())->assertOk();

    expect(deviceNotices($this->companyId))->toBe([]);
});

it('opakování jobu druhé oznámení nezaloží a push nese stejný klíč sloučení', function () {
    $newDevice = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->userId), new RegisterDevice($newDevice, 'android', 'fcm-nove'));
    $job = new AnnounceNewDevice($this->userId, $newDevice, (string) Str::uuid7(), 'android');

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(deviceNotices($this->companyId))->toHaveCount(1)
        ->and(array_column($this->ios->sent, 'token'))->toBe(['apns-a', 'apns-a'])
        ->and($this->ios->sent[0]['message']->collapseKey)->toBe($this->ios->sent[1]['message']->collapseKey)
        ->and($this->android->sent)->toBe([]);
});

it('uživatel ve dvou firmách dostane oznámení v každé a push jednou', function () {
    $second = Companies::create('Druhá firma');
    Companies::addMember($second, UserContext::run($this->userId, fn () => User::query()->findOrFail($this->userId)));
    NotificationsGrant::give($second->id, $this->userId);

    SignIns::phone($this, $this->phone, [], SignIns::device('android'))->assertOk();

    expect(deviceNotices($this->companyId))->toHaveCount(1)
        ->and(deviceNotices($second->id))->toHaveCount(1)
        ->and($this->ios->sent)->toHaveCount(1);
});

it('push jde za firmu, ve které má uživatel oznámení povolená; bez povolení v žádné zůstanou oznámení a e-mail', function () {
    $second = Companies::create('Druhá firma');
    Companies::addMember($second, UserContext::run($this->userId, fn () => User::query()->findOrFail($this->userId)));
    $revoke = fn (string $companyId) => expect(app(Actions::class)->run(Actor::tradesman($companyId, $this->userId), new RevokeAccess('notifications'))->ok())->toBeTrue();
    $revoke($this->companyId);
    NotificationsGrant::give($second->id, $this->userId);

    SignIns::phone($this, $this->phone, [], SignIns::device('android'))->assertOk();

    $inSecond = CompanyContext::run($second->id, fn () => Proposal::query()->value('id'));
    expect($this->ios->sent)->toHaveCount(1)
        ->and($this->ios->sent[0]['message']->data['proposal_id'])->toBe($inSecond);

    $revoke($second->id);
    SignIns::phone($this, $this->phone, [], SignIns::device('android'))->assertOk();

    expect($this->ios->sent)->toHaveCount(1)
        ->and(deviceNotices($this->companyId))->toHaveCount(2)
        ->and(deviceEmails())->toHaveCount(2);
});

it('platforma bez názvu je věta bez závorky', function () {
    $newDevice = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->userId), new RegisterDevice($newDevice, 'android', null));

    app()->call([new AnnounceNewDevice($this->userId, $newDevice, (string) Str::uuid7(), 'neznama'), 'handle']);

    expect(deviceNotices($this->companyId)[0]['payload'])->toBe(['text' => 'K tvému účtu se přihlásilo nové zařízení. Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.']);
});

it('nové zařízení pošle na e-mail účtu jeden systémový e-mail s věcným předmětem a platformou', function () {
    SignIns::phone($this, $this->phone, [], SignIns::device('android'))->assertOk();

    expect(deviceEmails())->toBe([[
        'to' => 'jana.hajkova@example.cz', 'from' => config('email.system_from'), 'subject' => 'Nové zařízení u tvého účtu', 'text' => NEW_DEVICE_EMAIL_TEXT, 'company' => null,
    ]]);
});

it('první zařízení ani nové přihlášení na známém zařízení e-mail neposílají', function () {
    expect(deviceEmails())->toBe([]);
    $phoneB = SignIns::device('android');
    SignIns::phone($this, $this->phone, [], $phoneB)->assertOk();

    SignIns::phone($this, $this->phone, [], $phoneB)->assertOk();
    SignIns::phone($this, $this->phone, [], $this->phoneA)->assertOk();

    expect(deviceEmails())->toHaveCount(1);
});

it('opakování jobu druhý e-mail nepošle; uživatel ve dvou firmách dostane jeden', function () {
    $second = Companies::create('Druhá firma');
    Companies::addMember($second, UserContext::run($this->userId, fn () => User::query()->findOrFail($this->userId)));
    $newDevice = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->userId), new RegisterDevice($newDevice, 'android', 'fcm-nove'));
    $job = new AnnounceNewDevice($this->userId, $newDevice, (string) Str::uuid7(), 'android');

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(deviceEmails())->toHaveCount(1)
        ->and(deviceNotices($this->companyId))->toHaveCount(1)
        ->and(deviceNotices($second->id))->toHaveCount(1);
});

it('platforma bez názvu je e-mail bez závorky; účet bez uložené adresy žádný nedostane', function () {
    app()->call([new AnnounceNewDevice($this->userId, (string) Str::uuid7(), (string) Str::uuid7(), 'neznama'), 'handle']);
    expect(deviceEmails())->toHaveCount(1)
        ->and(deviceEmails()[0]['text'])->toBe("Ahoj,\n\nk tvému účtu v Remeslobotovi se přihlásilo nové zařízení.\n\nJestli jsi to ty, nemusíš dělat nic. Jestli o něm nevíš, otevři aplikaci a v Účtu v části Zařízení ho odhlas.");

    app(NewDeviceEmail::class)->send((string) Str::uuid7(), 'Android');

    expect(deviceEmails())->toHaveCount(1);
});
