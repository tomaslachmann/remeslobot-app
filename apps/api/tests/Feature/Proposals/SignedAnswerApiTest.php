<?php

use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Firmy;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Kontrakt;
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
    $this->company = Firmy::find($this->companyId);
    $this->room = Proposals::room($this->company);
    $this->key = DeviceKey::registeredFor($this->userId);
    $this->approval = Proposals::approval($this->company, $this->room, ['type' => 'test_money', 'input' => []]);
    $this->hash = Proposals::load($this->company, $this->approval)->payload_hash;
});

/** @param array<string, mixed> $signed */
function signedAnswer(mixed $test, array $signed): TestResponse
{
    return $test->withToken($test->token)->postJson(
        "/api/companies/{$test->companyId}/proposals/{$test->approval}/answer",
        ['answer' => ['decision' => 'approve'], ...$signed],
        IdempotencyKey::header((string) Str::uuid7()),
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
    Kontrakt::odpovida($response, 'POST', SIGNED_ANSWER_PATH);
    expect(Proposals::load($this->company, $this->approval))->status->toBe(ProposalStatus::Answered)->signature->toBe($signature);
});

it('neplatný podpis je `rejected_signature` a návrh dál čeká', function () {
    $response = signedAnswer($this, ['payload_hash' => $this->hash, 'signature' => base64_encode('nesmysl')]);

    $response->assertUnprocessable()->assertJsonPath('code', 'rejected_signature');
    Kontrakt::odpovida($response, 'POST', SIGNED_ANSWER_PATH);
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
