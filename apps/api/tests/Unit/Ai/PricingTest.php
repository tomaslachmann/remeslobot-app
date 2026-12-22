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

it('volání s opakováním stojí součet pokusů: dlouhý je jen pokus, který hranici sám překročil, a zaokrouhlí se až součet', function () {
    $rates = fn (float $rate) => ['input' => $rate, 'output' => $rate, 'cache_read' => $rate, 'cache_write_short' => $rate, 'cache_write_long' => $rate];
    $pricing = new Pricing(['model' => [...$rates(0.5), 'long_prompt' => ['above_tokens' => 100, 'prices' => $rates(3)]]], 'model');
    $short = new Usage(inputTokens: 61);

    $usage = $short->plus($short)->plus(new Usage(inputTokens: 101));

    // 30,5 + 30,5 + 303.
    expect($usage->inputTokens)->toBe(223)
        ->and($pricing->microUsd('model', $usage))->toBe(364)
        ->and($pricing->estimateMicroUsd($usage))->toBe(364);
});

it('součet pokusů sčítá každou kolonku spotřeby zvlášť', function () {
    $sum = (new Usage(1, 2, 3, 4, 5))->plus(new Usage(10, 20, 30, 40, 50));

    expect([$sum->inputTokens, $sum->outputTokens, $sum->cacheReadTokens, $sum->cacheWriteShortTokens, $sum->cacheWriteLongTokens])
        ->toBe([11, 22, 33, 44, 55]);
});
