<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Internal\Recording\Pricing;
use App\Domain\Ai\Internal\Spending\CallSpend;
use App\Domain\Ai\Prompt;

/**
 * Kolik volání stálo tak, jak ho počítá útrata firmy ({@see CallSpend}, jedna definice): cena z ceníku,
 * u modelu mimo ceník odhad, bez usage nula. Pro měřiče mimo modul ({@see CallMeter}), kterým cena záznamu
 * volání nestačí, protože u modelu mimo ceník je `null` (strop útraty tahu, #196).
 */
final readonly class CallCost
{
    public function __construct(private Pricing $pricing) {}

    public function microUsd(Prompt $prompt, CallMeasurement $call): int
    {
        return CallSpend::of($call, $this->pricing, $prompt)->costMicroUsd;
    }
}
