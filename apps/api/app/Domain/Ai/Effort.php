<?php

namespace App\Domain\Ai;

use InvalidArgumentException;

/**
 * Úsilí modelu: jak důkladně přemýšlí a kolik tokenů utratí. Hodnoty jsou průnik úrovní
 * Anthropic Messages a OpenAI Responses; `null` v {@see Prompt}
 * znamená výchozí hodnotu z konfigurace, a když ani ta není, výchozí hodnotu modelu.
 */
enum Effort: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Xhigh = 'xhigh';
    case Max = 'max';

    /**
     * Výchozí úsilí z konfigurace (`ai.effort`, `AI_EFFORT`); prázdné = žádné.
     *
     * @throws InvalidArgumentException když hodnotu doména nezná
     */
    public static function fromConfig(mixed $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (is_string($value) ? self::tryFrom($value) : null)
            ?? throw new InvalidArgumentException(sprintf('Neznámé úsilí modelu `%s` (AI_EFFORT).', is_scalar($value) ? $value : get_debug_type($value)));
    }
}
