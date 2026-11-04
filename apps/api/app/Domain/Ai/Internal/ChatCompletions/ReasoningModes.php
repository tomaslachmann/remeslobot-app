<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\Provider\ModelFamily;
use App\Domain\Ai\Thinking;

/**
 * Převod podle dokumentace Mistralu ověřené 4. 11. 2026:
 * https://docs.mistral.ai/studio/conversations/reasoning
 * Small 4 a Medium 3.5 podporují none/high, Large 4 low/medium/high.
 * Neznámé modely dostanou při explicitním adaptivním úsilí konzervativní high.
 */
final class ReasoningModes
{
    private const array BINARY = ['low' => 'high', 'medium' => 'high', 'high' => 'high', 'xhigh' => 'high', 'max' => 'high'];

    private const array LARGE = ['low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'high', 'max' => 'high'];

    private const array MODELS = [
        'mistral-small-2603' => ['off' => 'none', 'minimal' => 'none', 'adaptive' => self::BINARY],
        'mistral-small-4' => ['off' => 'none', 'minimal' => 'none', 'adaptive' => self::BINARY],
        'mistral-medium-3-5' => ['off' => 'none', 'minimal' => 'none', 'adaptive' => self::BINARY],
        'mistral-large-4' => ['off' => null, 'minimal' => 'low', 'adaptive' => self::LARGE],
    ];

    public static function param(string $model, Thinking $thinking, ?Effort $effort): ?string
    {
        if ($thinking !== Thinking::Adaptive) {
            return ModelFamily::limitedThinking($model, $thinking, self::MODELS);
        }
        if ($effort === null) {
            return null;
        }

        return (ModelFamily::find($model, self::MODELS)['adaptive'] ?? self::BINARY)[$effort->value];
    }
}
