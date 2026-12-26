<?php

use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->secret = Str::random(48);
    config(['services.voice.spend_secret' => $this->secret]);
    $this->report = [
        'company_id' => $this->company->id,
        'call_id' => (string) Str::uuid(),
        'occurred_at' => time(),
        'model' => 'gemini-3.8-flash-lite-tts',
        'input_tokens' => 100,
        'output_tokens' => 200,
    ];
});

it('přijme výkaz po ztracené odpovědi znovu, útratu přičte jen jednou', function () {
    $this->withToken($this->secret)->postJson('/internal/speech-spend', $this->report)->assertNoContent();
    $cost = CompanySpends::of($this->company)->sole()->cost_microusd;
    $this->withToken($this->secret)->postJson('/internal/speech-spend', $this->report)->assertNoContent();
    expect($cost)->toBeGreaterThan(0)
        ->and(CompanySpends::of($this->company)->sole()->cost_microusd)->toBe($cost);
});

it('bez tajemství služby ani při prázdném nastavení nic nezapíše', function () {
    $this->postJson('/internal/speech-spend', $this->report)->assertUnauthorized();
    $this->withToken(Str::random(48))->postJson('/internal/speech-spend', $this->report)->assertUnauthorized();
    config(['services.voice.spend_secret' => '']);
    $this->withToken('')->postJson('/internal/speech-spend', $this->report)->assertUnauthorized();
    expect(CompanySpends::of($this->company))->toBeEmpty();
});

it('odmítne vadný výkaz i podstrčenou cenu', function (array $change) {
    $this->withToken($this->secret)->postJson('/internal/speech-spend', $change + $this->report)->assertUnprocessable();
    expect(CompanySpends::of($this->company))->toBeEmpty();
})->with([
    [['company_id' => '']],
    [['call_id' => 'x']],
    [['model' => 'unknown']],
    [['occurred_at' => 1]],
    [['output_tokens' => -1]],
    [['input_tokens' => '100']],
    [['cost_microusd' => 1]],
]);
