<?php

namespace App\Domain\Ai\Internal\ChatCompletions;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\Provider\ModelFamily;
use App\Domain\Ai\Thinking;

final class ReasoningModes
{
    private const array MODELS = [
        'mistral-small-2603' => ['off' => 'none', 'minimal' => 'none'],
        'mistral-small-4' => ['off' => 'none', 'minimal' => 'none'],
        'mistral-medium-3-5' => ['off' => 'none', 'minimal' => 'none'],
        'mistral-large-4' => ['off' => null, 'minimal' => 'low'],
    ];

    public static function param(string $model, Thinking $thinking, ?Effort $effort): ?string
    {
        if ($thinking !== Thinking::Adaptive) {
            return ModelFamily::limitedThinking($model, $thinking, self::MODELS);
        }
        if ($effort === null) {
            return null;
        }
        if (ModelFamily::find($model, ['mistral-large-4' => true]) !== null) {
            return match ($effort) {
                Effort::Low => 'low',
                Effort::Medium => 'medium',
                default => 'high',
            };
        }
        if (ModelFamily::find($model, self::MODELS) !== null) {
            return 'high';
        }

        return $effort === Effort::Max ? 'xhigh' : $effort->value;
    }
}
