<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Podepsaný souhlas s návrhem přes API (#275, #170): telefon podepíše skutečným klíčem zprávu
 * `ProposalSignature` a server ji ověří. Bez podpisu to hlídá `ProposalsApiTest`, vnitřní akci
 * odloženého příkazu `tests/Integration/Proposals/SignedCommandTest`.
 */

const SIGNED_ANSWER_PATH = '/companies/{company}/proposals/{proposal}/answer';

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

/** @param array<string, mixed> $signed */
function signedAnswer(mixed $test, array $signed, ?string $key = null): TestResponse
{
    return $test->withToken($test->token)->postJson(
        "/api/companies/{$test->companyId}/proposals/{$test->approval}/answer",
        ['answer' => ['decision' => 'approve'], ...$signed],
        IdempotencyKey::header($key ?? (string) Str::uuid7()),
    );
}

function approvalMessage(mixed $test, string $hash): string
{
    return ProposalSignature::message($test->companyId, $test->approval, $hash, ['decision' => 'approve']);
}

it('souhlas s platným podpisem projde a podpis se uloží k návrhu', function () {
    $signature = $this->key->sign(approvalMessage($this, $this->hash));

    $response = signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => $signature]);

    $response->assertOk();
    ApiContract::matches($response, 'POST', SIGNED_ANSWER_PATH);
    expect(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Answered)->signature->toBe($signature);
});

it('neplatný podpis je `rejected_signature` a návrh dál čeká', function () {
    $response = signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => base64_encode('nesmysl')]);

    $response->assertUnprocessable()->assertJsonPath('code', 'rejected_signature');
    ApiContract::matches($response, 'POST', SIGNED_ANSWER_PATH);
    expect(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Pending)->signature->toBeNull();
});

it('platný podpis jiného obsahu je `payload_changed` a návrh dál čeká', function () {
    $other = str_repeat('0', 64);

    $response = signedAnswer($this, ['payload_hash' => $other, 'signature' => $this->key->sign(approvalMessage($this, $other))]);

    $response->assertUnprocessable()->assertJsonPath('code', 'payload_changed');
    expect(Proposals::load($this->company, $this->approval)->status)->toBe(ProposalStatus::Pending);
});

it('podpis pro jinou firmu ani jiný návrh neprojde', function () {
    $otherProposal = Proposals::approval($this->company, $this->room, ['type' => 'test_money', 'input' => []]);
    $forOtherProposal = ProposalSignature::message($this->companyId, $otherProposal, $this->hash, ['decision' => 'approve']);
    $forOtherCompany = ProposalSignature::message((string) Str::uuid7(), $this->approval, $this->hash, ['decision' => 'approve']);

    signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => $this->key->sign($forOtherProposal)])
        ->assertUnprocessable()->assertJsonPath('code', 'rejected_signature');
    signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => $this->key->sign($forOtherCompany)])
        ->assertUnprocessable()->assertJsonPath('code', 'rejected_signature');
});

it('podpis člena cizí firmy na návrh firmy neprojde: 404 jako cizí návrh', function () {
    ['token' => $foreignToken] = CompanyDetailsApi::owner($this);

    $this->withToken($foreignToken)->postJson(
        "/api/companies/{$this->companyId}/proposals/{$this->approval}/answer",
        ['answer' => ['decision' => 'approve'], 'payload_hash' => $this->hash, 'signature' => $this->key->sign(approvalMessage($this, $this->hash))],
        IdempotencyKey::header((string) Str::uuid7()),
    )->assertNotFound();

    expect(Proposals::load($this->company, $this->approval)->status)->toBe(ProposalStatus::Pending);
});

it('samotný otisk nebo samotný podpis neprojde validací', function (array $body, string $missing) {
    signedAnswer($this, $body)->assertUnprocessable()->assertJsonValidationErrors($missing);
})->with([
    'podpis bez otisku' => [['signature' => 'abc'], 'payload_hash'],
    'otisk bez podpisu' => [['payload_hash' => str_repeat('a', 64)], 'signature'],
    'otisk špatné délky' => [['payload_hash' => 'abc', 'signature' => 'abc'], 'payload_hash'],
]);

/*
 * Nový podpis se stejným klíčem idempotence (ADR 0038, rozhodnutí manažera k PR #509): odmítnutý
 * podpis jde po nápravě poslat znovu, ověří se při každém skutečném pokusu a přehrání hotové akce
 * nic neprovede. Podpis není součást porovnávaného vstupu.
 */

/** Záznamy odpovědi s tímto klíčem: výsledky pokusů a jestli vstup podpis nenese. */
function signedAnswerAttempts(mixed $test, string $key): array
{
    $rows = CompanyContext::run($test->companyId, fn () => DB::table('action_invocations')->where('idempotency_key', $key)->orderBy('id')->get(['outcome', 'input']));

    return ['outcomes' => $rows->pluck('outcome')->all(), 'inputs' => $rows->pluck('input')->implode('')];
}

it('přes API: odmítnutý podpis, doregistrace klíče a nový podpis se stejným klíčem projde', function () {
    $key = (string) Str::uuid7();
    $late = DeviceKey::generate((string) UserContext::run($this->userId, fn () => app(AccessTokens::class)->deviceId($this->token)));
    $message = approvalMessage($this, $this->hash);

    signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => $late->sign($message)], $key)
        ->assertUnprocessable()->assertJsonPath('code', 'rejected_signature');
    expect(Proposals::load($this->company, $this->approval)->status)->toBe(ProposalStatus::Pending);

    $this->withToken($this->token)->putJson("/api/devices/{$late->deviceId}", ['platform' => 'ios', 'push_token' => null, 'signing_public_key' => $late->public], IdempotencyKey::header())->assertOk();
    $signature = $late->sign($message);
    $signed = signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => $signature], $key);

    $signed->assertOk();
    $attempts = signedAnswerAttempts($this, $key);
    expect(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Answered)->signature->toBe($signature)
        ->and($attempts['outcomes'])->toBe(['rejected_signature', 'ok'])
        ->and($attempts['inputs'])->not->toContain($signature);
});

it('přes doménu: odmítnutý podpis, doregistrace klíče a nový podpis se stejným klíčem projde', function () {
    $key = (string) Str::uuid7();
    $late = DeviceKey::generate();
    $message = approvalMessage($this, $this->hash);

    $rejected = Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $late->sign($message)), $key);
    app(Actions::class)->run(Actor::user($this->userId), new RegisterSigningKey($late->deviceId, 'ios', null, $late->public));
    $signed = Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $late->sign($message)), $key);

    expect($rejected->outcome)->toBe(Outcome::RejectedSignature)
        ->and($signed->outcome)->toBe(Outcome::Ok)
        ->and($signed->replayed)->toBeFalse()
        ->and(signedAnswerAttempts($this, $key)['outcomes'])->toBe(['rejected_signature', 'ok']);
});

it('přehrání hotové odpovědi s jiným podpisem nic neprovede a podpis na návrhu nezmění', function () {
    $key = (string) Str::uuid7();
    $signature = $this->key->sign(approvalMessage($this, $this->hash));
    Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, $signature), $key);

    $replayed = Proposals::answer($this->company, $this->userId, $this->approval, ['decision' => 'approve'], new DeviceSignature($this->hash, base64_encode('nesmysl')), $key);

    expect($replayed)->outcome->toBe(Outcome::Ok)->replayed->toBeTrue()
        ->and(Proposals::load($this->company, $this->approval)->signature)->toBe($signature)
        ->and(signedAnswerAttempts($this, $key)['outcomes'])->toBe(['ok']);
});

it('stejný klíč s jiným otiskem obsahu je dál jiný příkaz', function () {
    $key = (string) Str::uuid7();
    $other = str_repeat('0', 64);
    signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => base64_encode('nesmysl')], $key)->assertUnprocessable();

    signedAnswer($this, ['payload_hash' => $other, 'signature' => $this->key->sign(approvalMessage($this, $other))], $key)
        ->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
});
