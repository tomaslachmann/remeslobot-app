<?php

namespace App\Domain\Ai\Internal\OpenAiResponses;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\Provider\ModelFamily;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;

/**
 * Doménové přemýšlení a úsilí jako `reasoning.effort` Responses API. OpenAI má jeden knoflík:
 * vypnuté přemýšlení je úsilí `none`, takže úsilí z `Promptu` platí jen pro `adaptive`.
 *
 * Podporované úrovně podle stránek modelů v dokumentaci OpenAI (2. 11. 2026, živé ověření #129):
 * GPT-6 Luna `none`, `low`–`max`; GPT-6 Astra a GPT-6.1 Sol `low`–`max` (bez `none` i `minimal`),
 * `minimal` u nich proto znamená `low`. Model, který tabulka nezná, dostane jen `adaptive`.
 */
final class ReasoningModes
{
    /** Rodina modelu => `reasoning.effort` pro `off` a `minimal`; `null` = model to neumí. */
    private const array MODELS = [
        'gpt-6-luna' => ['off' => 'none', 'minimal' => 'none'],
        'gpt-6-astra' => ['off' => null, 'minimal' => 'low'],
        'gpt-6.1-sol' => ['off' => null, 'minimal' => 'low'],
    ];

    /**
     * @return array{effort: string}|null `null` = výchozí úsilí modelu
     *
     * @throws ModelFailed když model danou kombinaci neumí
     */
    public static function param(string $model, Thinking $thinking, ?Effort $effort): ?array
    {
        if ($thinking === Thinking::Adaptive) {
            return $effort === null ? null : ['effort' => $effort->value];
        }

        return ['effort' => ModelFamily::limitedThinking($model, $thinking, self::MODELS)];
    }
}
