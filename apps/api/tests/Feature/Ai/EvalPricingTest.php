<?php

use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Usage;

it('počítá ceny kandidátů v EU včetně cache a vstupu, který překročí práh dlouhého kontextu', function () {
    $pricing = app(Pricing::class);
    // Mistral EU: $0.165 input, $0.0165 cached input, $0.66 output / 1M tokenů.
    expect($pricing->microUsd('mistral-small-2603', new Usage(inputTokens: 100_000, outputTokens: 100_000, cacheReadTokens: 100_000)))
        ->toBe(84_150)
        // Azure EU: do 272k včetně krátký ceník, nad ním vyšší ceník pro celý požadavek.
        ->and($pricing->microUsd('gpt-6-luna', new Usage(inputTokens: 172_000, outputTokens: 100_000, cacheReadTokens: 100_000)))
        ->toBe(81_840)
        ->and($pricing->microUsd('gpt-6-luna', new Usage(inputTokens: 172_001, outputTokens: 100_000, cacheReadTokens: 100_000)))
        ->toBe(133_680)
        ->and($pricing->microUsd('gpt-6-luna', new Usage(cacheWriteShortTokens: 100_000, cacheWriteLongTokens: 100_000)))
        ->toBe(30_000);
});

/*
 * Přejmenování zápisu do cache podle `CacheLifetime` (#754) nemění ceny: stejná spotřeba stojí
 * podle ceníku v konfiguraci tolik, kolik před ním. Částky jsou spočtené ceníkem před změnou.
 */
it('stejná spotřeba stojí podle ceníku stejně jako před přejmenováním zápisu do cache', function (string $model, Usage $usage, int $microUsd) {
    expect(app(Pricing::class)->microUsd($model, $usage))->toBe($microUsd);
})->with([
    'Haiku' => ['claude-haiku-5-5', new Usage(10_000, 2_000, 50_000, 3_000, 4_000), 3_675],
    'Haiku nad prahem dlouhého promptu' => ['claude-haiku-5-5', new Usage(60_000, 2_000, 50_000, 3_000, 4_000), 43_375],
    'Opus' => ['claude-opus-5-5', new Usage(10_000, 2_000, 50_000, 3_000, 4_000), 137_000],
    'Sonnet' => ['claude-sonnet-5-5', new Usage(10_000, 2_000, 50_000, 3_000, 4_000), 68_500],
    'Mistral' => ['mistral-small-2603', new Usage(10_000, 2_000, 50_000, 3_000, 4_000), 4_950],
    'GPT-6 Luna' => ['gpt-6-luna', new Usage(10_000, 2_000, 50_000, 3_000, 4_000), 4_050],
    'GPT-6 Luna nad prahem dlouhého promptu' => ['gpt-6-luna', new Usage(220_000, 2_000, 50_000, 3_000, 4_000), 57_900],
]);
