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
     * Úsilí z konfigurace; prázdné = žádné.
     *
     * @param  string  $setting  co hodnotu nastavuje, aby chybová hláška radila správně
     *
     * @throws InvalidArgumentException když hodnotu doména nezná
     */
    public static function fromConfig(mixed $value, string $setting): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (is_string($value) ? self::tryFrom($value) : null)
            ?? throw new InvalidArgumentException(sprintf('Neznámé úsilí modelu `%s` (%s).', is_scalar($value) ? $value : get_debug_type($value), $setting));
    }
}
