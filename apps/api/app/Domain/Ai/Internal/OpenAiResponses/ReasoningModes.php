<?php

namespace App\Domain\Ai\Internal\OpenAiResponses;

use App\Domain\Ai\Effort;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;

/**
 * Doménové přemýšlení a úsilí jako `reasoning.effort` Responses API. OpenAI má jeden knoflík:
 * vypnuté přemýšlení je úsilí `none`, takže úsilí z `Promptu` platí jen pro `adaptive`
 * (ověřeno v dokumentaci OpenAI „Reasoning models“ 2. 11. 2026, živé ověření #129).
 *
 * Modely bez `none` (tabulka níže) přemýšlení vypnout neumí; `minimal` u nich znamená
 * nejnižší úsilí, které mají. Kombinaci, kterou model neumí, odmítne před odesláním requestu.
 */
final class ReasoningModes
{
    /** Rodina modelu => nejnižší úsilí, které model umí, když neumí `none`. */
    private const array WITHOUT_NONE = [
        'gpt-6-astra' => 'low',
        'gpt-6.1-sol' => 'low',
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

        $lowest = self::lowestOf($model);

        if ($lowest !== null && $thinking === Thinking::Off) {
            throw ModelFailed::because("Model `{$model}` neumí přemýšlení `off`.");
        }

        return ['effort' => $lowest ?? 'none'];
    }

    private static function lowestOf(string $model): ?string
    {
        foreach (self::WITHOUT_NONE as $family => $lowest) {
            if (str_contains($model, $family)) {
                return $lowest;
            }
        }

        return null;
    }
}
