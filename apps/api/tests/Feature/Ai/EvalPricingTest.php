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
        ->and($pricing->microUsd('gpt-6-luna', new Usage(cacheWrite5mTokens: 100_000, cacheWrite1hTokens: 100_000)))
        ->toBe(30_000);
});
