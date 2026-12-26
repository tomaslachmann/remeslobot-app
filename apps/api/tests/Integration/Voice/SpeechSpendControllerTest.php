<?php

use App\Domain\Ai\Internal\Spending\RecoverCompanySpend;
use Illuminate\Support\Facades\Log;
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

it('přerušené čtení bez zvukových tokenů započte odhadem z délky zvuku', function () {
    $this->withToken($this->secret)->postJson('/internal/speech-spend', ['output_tokens' => 0, 'audio_ms' => 4000] + $this->report)->assertNoContent();

    // 100 textových tokenů po 1 USD a 4 s × 25 zvukových tokenů po 12 USD za milion.
    $day = CompanySpends::of($this->company)->sole();
    expect([$day->cost_microusd, $day->estimated_calls, $day->unknown_usage_calls])->toBe([1300, 1, 0]);
});

it('výkaz neznámé firmy odmítne napořád, nic nezařadí do fronty', function () {
    $this->withToken($this->secret)->postJson('/internal/speech-spend', ['company_id' => (string) Str::uuid()] + $this->report)->assertUnprocessable();

    expect(CompanySpends::table()->count())->toBe(0)->and(CompanySpends::queue()->count())->toBe(0);
});

it('když nejde zapsat ani zařadit do fronty, odpoví 503 a opakovaný výkaz útratu dopíše jednou', function () {
    $alarms = CompanySpends::captureAlarms();
    $queue = 'queue.connections.'.RecoverCompanySpend::QUEUE_CONNECTION.'.table';
    $table = config($queue);
    config([$queue => 'missing_queue']);
    CompanySpends::whileUnwritable(fn () => $this->withToken($this->secret)->postJson('/internal/speech-spend', $this->report)->assertServiceUnavailable());
    config([$queue => $table]);

    expect(CompanySpends::queue()->count())->toBe(0)
        ->and($alarms)->toHaveCount(1)
        ->and($alarms[0][1]['call_id'])->toBe($this->report['call_id']);

    foreach ([1, 2] as $delivery) {
        $this->withToken($this->secret)->postJson('/internal/speech-spend', $this->report)->assertNoContent();
    }
    // 100 textových tokenů po 1 USD a 200 zvukových po 12 USD za milion.
    expect(CompanySpends::costOf($this->company))->toBe(2500);
});

it('odmítnuté tajemství je vidět v logu, i nenastavené', function () {
    Log::spy();
    $this->withToken(Str::random(48))->postJson('/internal/speech-spend', $this->report)->assertUnauthorized();
    config(['services.voice.spend_secret' => 'short']);
    $this->withToken('short')->postJson('/internal/speech-spend', $this->report)->assertUnauthorized();

    foreach (['unverified', 'not_configured'] as $reason) {
        Log::shouldHaveReceived('warning')->with('Požadavek služby voice odmítnut.', ['reason' => $reason])->once();
    }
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
    [['model' => '']],
    [['occurred_at' => 1]],
    'čas v budoucnosti' => [['occurred_at' => time() + 3600]],
    'čas v milisekundách' => [['occurred_at' => time() * 1000]],
    [['output_tokens' => -1]],
    [['input_tokens' => '100']],
    [['input_tokens' => 1_000_001]],
    [['output_tokens' => 1_000_001]],
    [['audio_ms' => -1]],
    [['audio_ms' => 1.5]],
    [['audio_ms' => 3_600_001]],
    [['cost_microusd' => 1]],
]);
