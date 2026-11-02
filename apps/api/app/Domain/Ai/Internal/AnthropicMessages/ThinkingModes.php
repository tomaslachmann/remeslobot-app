<?php

namespace App\Domain\Ai\Internal\AnthropicMessages;

use App\Domain\Ai\Effort;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;

/**
 * Doménové přemýšlení jako parametr `thinking` Messages API podle modelu (ověřeno v dokumentaci
 * Anthropic 2. 11. 2026, živé ověření #129):
 *
 * - Haiku 5.5 přemýšlení vypne (`disabled`), jen s úsilím nejvýš `high`.
 * - Sonnet 5.5 `disabled` odmítá; nejméně je `between_tools` (přemýšlí jen mezi voláními
 *   nástrojů), jen s úsilím nejvýš `high`.
 * - Opus 5.5 umí jen `adaptive`; nejméně, co dovolí, je `adaptive` s nižším úsilím.
 *
 * Kombinaci, kterou model neumí, odmítne před odesláním requestu, ne až poskytovatel. Model, který
 * tabulka nezná, dostane jen `adaptive`.
 */
final class ThinkingModes
{
    /** Rodina modelu => typ `thinking` pro `off` a `minimal`; `null` = model to neumí. */
    private const array MODELS = [
        'claude-haiku-5-5' => ['off' => 'disabled', 'minimal' => 'disabled'],
        'claude-sonnet-5-5' => ['off' => null, 'minimal' => 'between_tools'],
        'claude-opus-5-5' => ['off' => null, 'minimal' => 'adaptive'],
    ];

    /** Typy, které přemýšlení omezují a s vysokým úsilím je API odmítne. */
    private const array LIMITED = ['disabled', 'between_tools'];

    /** Úsilí, se kterým jde přemýšlení omezit; `null` = výchozí úsilí modelu (u těchto modelů nejvýš `high`). */
    private const array LIMITED_EFFORTS = [null, Effort::Low, Effort::Medium, Effort::High];

    /**
     * @param  string  $model  ID modelu u poskytovatele (i s geo profilem, např. `eu.anthropic.claude-haiku-5-5`)
     * @return array{type: string}
     *
     * @throws ModelFailed když model danou kombinaci neumí
     */
    public static function param(string $model, Thinking $thinking, ?Effort $effort): array
    {
        if ($thinking === Thinking::Adaptive) {
            return ['type' => 'adaptive'];
        }

        $modes = self::modesOf($model);
        $type = $modes === null ? null : $modes[$thinking->value];

        if ($type === null) {
            throw ModelFailed::because("Model `{$model}` neumí přemýšlení `{$thinking->value}`.");
        }

        if (in_array($type, self::LIMITED, true) && ! in_array($effort, self::LIMITED_EFFORTS, true)) {
            throw ModelFailed::because("Model `{$model}` neumí přemýšlení `{$thinking->value}` s úsilím `{$effort->value}`.");
        }

        return ['type' => $type];
    }

    /**
     * @return array{off: string|null, minimal: string}|null
     */
    private static function modesOf(string $model): ?array
    {
        foreach (self::MODELS as $family => $modes) {
            if (str_contains($model, $family)) {
                return $modes;
            }
        }

        return null;
    }
}
