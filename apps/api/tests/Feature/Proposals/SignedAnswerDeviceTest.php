<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Které zařízení souhlas potvrdilo (#516): podepsaný souhlas si nese ID zařízení a otisk klíče,
 * který podpis ověřil, i po odhlášení zařízení. Skutečný klíč P-256 a skutečné ověření, bez mocku.
 */

beforeEach(function () {
    Proposals::registerTestModules();
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($this->companyId);
    $this->room = Proposals::room($this->company);
    $this->key = DeviceKey::registeredFor($this->userId);
    $this->approval = Proposals::approval($this->company, $this->room, ['type' => 'test_money', 'input' => []]);
    $this->hash = Proposals::load($this->company, $this->approval)->payload_hash;
});

/** Otisk klíče spočítaný nezávisle na aplikaci: SHA-256 bajtů DER veřejného klíče. */
function keyFingerprint(DeviceKey $key): string
{
    return hash('sha256', base64_decode($key->public, true));
}

/** Podpis souhlasu s návrhem `$proposalId` (výchozí je návrh testu) klíčem `$key`. */
function approvalSignature(mixed $test, DeviceKey $key, ?string $proposalId = null): string
{
    $proposalId ??= $test->approval;

    return $key->sign(ProposalSignature::message($test->companyId, $proposalId, Proposals::load($test->company, $proposalId)->payload_hash, ['decision' => 'approve']));
}

function approveSignedBy(mixed $test, DeviceKey $key, ?string $proposalId = null): void
{
    $proposalId ??= $test->approval;
    $signed = new DeviceSignature(Proposals::load($test->company, $proposalId)->payload_hash, approvalSignature($test, $key, $proposalId));

    expect(Proposals::answer($test->company, $test->userId, $proposalId, ['decision' => 'approve'], $signed)->ok())->toBeTrue();
}

it('podepsaný souhlas přes API uloží zařízení a otisk klíče, který podpis ověřil', function () {
    $signature = approvalSignature($this, $this->key);

    $this->withToken($this->token)->postJson(
        "/api/companies/{$this->companyId}/proposals/{$this->approval}/answer",
        ['answer' => ['decision' => 'approve'], 'payload_hash' => $this->hash, 'signature' => $signature],
        IdempotencyKey::header((string) Str::uuid7()),
    )->assertOk();

    expect(Proposals::load($this->company, $this->approval))
        ->answered_by_device_id->toBe($this->key->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($this->key));
});

it('po odhlášení zařízení je u souhlasu pořád zařízení a otisk klíče', function () {
    approveSignedBy($this, $this->key);

    $this->key->revoke($this->userId);

    expect(UserContext::run($this->userId, fn () => DB::table('devices')->where('id', $this->key->deviceId)->exists()))->toBeFalse()
        ->and(Proposals::load($this->company, $this->approval))
        ->status->toBe(ProposalStatus::Answered)
        ->answered_by_device_id->toBe($this->key->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($this->key));
});

it('souhlas z jiného zařízení téhož uživatele uloží to druhé zařízení, z prvního to první', function () {
    $second = DeviceKey::registeredFor($this->userId);
    $other = Proposals::approval($this->company, $this->room, ['type' => 'test_money', 'input' => []]);

    approveSignedBy($this, $second);
    approveSignedBy($this, $this->key, $other);

    expect($second->deviceId)->not->toBe($this->key->deviceId)
        ->and(Proposals::load($this->company, $this->approval))
        ->answered_by_device_id->toBe($second->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($second))
        ->and(Proposals::load($this->company, $other))
        ->answered_by_device_id->toBe($this->key->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($this->key));
});

it('tentýž klíč na dvou zařízeních uloží u souhlasu zařízení s nižším ID, i když se zaregistrovalo později', function () {
    $ids = [(string) Str::uuid7(), (string) Str::uuid7()];
    sort($ids);
    [$lower, $higher] = $ids;
    $shared = DeviceKey::generate($higher)->registerFor($this->userId);
    $shared->onDevice($lower)->registerFor($this->userId);

    approveSignedBy($this, $shared);

    expect(Proposals::load($this->company, $this->approval))
        ->answered_by_device_id->toBe($lower)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($shared));
});

it('podepsaný souhlas bez zařízení, které podpis ověřilo, se neuloží', function () {
    $context = new ActionContext(Actor::tradesman($this->companyId, $this->userId), (string) Str::uuid7(), app(EventLog::class), approvalSignature($this, $this->key));
    $answer = fn () => CompanyContext::run($this->companyId, fn () => (new AnswerSignedProposal($this->approval, ['decision' => 'approve'], $this->hash))->handle($context));

    expect($answer)->toThrow(LogicException::class, 'nemá zařízení')
        ->and(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Pending)->signature->toBeNull();
});

it('odmítnutý podpis ani zamítnutí bez podpisu zařízení neuloží', function () {
    $unregistered = DeviceKey::generate();
    $signature = approvalSignature($this, $unregistered);

    Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $signature));
    expect(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Pending)->answered_by_device_id->toBeNull();

    Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'decline']);
    expect(Proposals::load($this->company, $this->approval))
        ->status->toBe(ProposalStatus::Answered)
        ->answered_by_device_id->toBeNull()
        ->answered_by_key_fingerprint->toBeNull();
});

it('izolace firem: cizí firma zařízení ani otisk klíče u souhlasu nevidí a nepřepíše', function () {
    approveSignedBy($this, $this->key);
    ['company' => $foreignCompany] = CompanyDetailsApi::owner($this);
    $foreign = Companies::find($foreignCompany);

    $seen = CompanyContext::run($foreignCompany, fn () => Proposal::query()->whereKey($this->approval)->exists());
    CompanyActions::run($foreign, new RunStatement(
        'update proposals set answered_by_device_id = ?, answered_by_key_fingerprint = ? where id = ?',
        [(string) Str::uuid7(), str_repeat('0', 64), $this->approval],
    ));

    expect($seen)->toBeFalse()
        ->and(Proposals::load($this->company, $this->approval))
        ->answered_by_device_id->toBe($this->key->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($this->key));
});

it('databáze nepustí zařízení bez otisku, otisk bez zařízení, otisk v jiném tvaru ani zařízení u nepodepsané odpovědi', function (string $assignment) {
    approveSignedBy($this, $this->key);

    expect(fn () => CompanyActions::run($this->company, new RunStatement("update proposals set {$assignment} where id = ?", [$this->approval])))
        ->toThrow(QueryException::class, 'proposals_signing_device_check');
})->with([
    'zařízení bez otisku' => ['answered_by_key_fingerprint = null'],
    'otisk bez zařízení' => ['answered_by_device_id = null'],
    'otisk velkými písmeny' => ["answered_by_key_fingerprint = repeat('A', 64)"],    'zařízení bez podpisu' => ['signature = null'],
]);
