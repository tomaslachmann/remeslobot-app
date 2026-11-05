<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Log;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanySpends;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;

/*
 * Volání bez ceny (#233, návrh §1.6): model mimo ceník se do útraty započte cenou Sonnetu a spustí
 * alarm provozovateli. Záznam volání cenu dál nezná, odhad je jen v agregátu.
 */

uses(CistaDatabaze::class);

it('volání bez ceny se započte cenou Sonnetu a spustí alarm provozovateli', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'model-mimo-cenik']);
    Log::spy();
    FakeModel::swap([Reply::withText('Dobrý den, pane Nováku', new Usage(inputTokens: 1000, outputTokens: 200, cacheReadTokens: 500))]);

    ModelCallRecords::callFor($a, 'Jsem Jan Novák');

    $spend = CompanySpends::of($a)->sole();

    expect(ModelCallRecords::all()->sole()->cost_microusd)->toBeNull()
        // 1000 × 2 + 200 × 10 + 500 × 0,1 = 4050 µUSD
        ->and($spend->cost_microusd)->toBe(4050)
        ->and([$spend->estimated_calls, $spend->unknown_usage_calls])->toBe([1, 0]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'mimo ceník')
        && $context['company_id'] === $a->id
        && $context['model'] === 'model-mimo-cenik'
        && ! str_contains((string) json_encode($context, JSON_UNESCAPED_UNICODE), 'Novák'));
});

it('volání s cenou se započte přesně a alarm nespustí', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'claude-haiku-5-5']);
    Log::spy();
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    ModelCallRecords::callFor($a);

    $spend = CompanySpends::of($a)->sole();

    expect($spend->cost_microusd)->toBe(100)
        ->and($spend->estimated_calls)->toBe(0);
    Log::shouldNotHaveReceived('critical');
});

it('eval s modelem mimo ceník alarm nespustí: není to útrata firmy', function () {
    config(['ai.model' => 'model-mimo-cenik']);
    Log::spy();
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    ModelCallRecords::callEval();

    Log::shouldNotHaveReceived('critical');
});

it('model pro odhad je v ceníku z konfigurace', function () {
    expect(config('ai.unpriced_estimate_model'))->toBe('claude-sonnet-5-5')
        ->and(app(Pricing::class)->estimateMicroUsd(new Usage(inputTokens: 1000)))->toBe(2000);
});
