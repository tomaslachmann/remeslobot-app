<?php

use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Usage;

it('použije hranici a sazby konkrétního modelu i pro jiný limit než 100 tisíc', function () {
    $pricing = new Pricing([
        'model' => [
            'input' => 1, 'output' => 2, 'cache_read' => 1, 'cache_write_short' => 1, 'cache_write_long' => 1,
            'long_prompt' => ['above_tokens' => 200_000, 'prices' => [
                'input' => 3, 'output' => 4, 'cache_read' => 3, 'cache_write_short' => 3, 'cache_write_long' => 3,
            ]],
        ],
    ], 'model');

    expect($pricing->microUsd('model', new Usage(inputTokens: 100_000, outputTokens: 2, cacheReadTokens: 100_000)))
        ->toBe(200_004)
        ->and($pricing->microUsd('model', new Usage(inputTokens: 100_000, outputTokens: 2, cacheReadTokens: 100_000, cacheWriteLongTokens: 1)))
        ->toBe(600_011);
});

it('odmítne model pro odhad, který není v ceníku: odhad by byl tichá nula', function () {
    $rates = ['input' => 1, 'output' => 2, 'cache_read' => 1, 'cache_write_short' => 1, 'cache_write_long' => 1];

    expect(fn () => new Pricing(['model' => $rates], 'jiny-model'))->toThrow(InvalidArgumentException::class, 'jiny-model')
        ->and((new Pricing(['model' => $rates], 'model'))->estimateMicroUsd(new Usage(inputTokens: 10, outputTokens: 1)))->toBe(12);
});
