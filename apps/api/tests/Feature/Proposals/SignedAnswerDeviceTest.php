<?php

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

function approveSignedBy(mixed $test, DeviceKey $key): void
{
    $signature = $key->sign(ProposalSignature::message($test->companyId, $test->approval, $test->hash, ['decision' => 'approve']));

    expect(Proposals::answer($test->company, $test->userId, $test->approval, ['decision' => 'approve'], new DeviceSignature($test->hash, $signature))->ok())->toBeTrue();
}

it('podepsaný souhlas přes API uloží zařízení a otisk klíče, který podpis ověřil', function () {
    $signature = $this->key->sign(ProposalSignature::message($this->companyId, $this->approval, $this->hash, ['decision' => 'approve']));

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

it('souhlas z jiného zařízení téhož uživatele uloží to druhé zařízení', function () {
    $second = DeviceKey::registeredFor($this->userId);

    approveSignedBy($this, $second);

    expect($second->deviceId)->not->toBe($this->key->deviceId)
        ->and(Proposals::load($this->company, $this->approval))
        ->answered_by_device_id->toBe($second->deviceId)
        ->answered_by_key_fingerprint->toBe(keyFingerprint($second));
});

it('odmítnutý podpis ani zamítnutí bez podpisu zařízení neuloží', function () {
    $unregistered = DeviceKey::generate();
    $signature = $unregistered->sign(ProposalSignature::message($this->companyId, $this->approval, $this->hash, ['decision' => 'approve']));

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

it('databáze nepustí zařízení bez otisku, otisk v jiném tvaru ani zařízení u nepodepsané odpovědi', function (string $assignment) {
    approveSignedBy($this, $this->key);

    expect(fn () => CompanyActions::run($this->company, new RunStatement("update proposals set {$assignment} where id = ?", [$this->approval])))
        ->toThrow(QueryException::class, 'proposals_signing_device_check');
})->with([
    'zařízení bez otisku' => ['answered_by_key_fingerprint = null'],
    'otisk velkými písmeny' => ["answered_by_key_fingerprint = repeat('A', 64)"],
    'zařízení bez podpisu' => ['signature = null'],
]);
