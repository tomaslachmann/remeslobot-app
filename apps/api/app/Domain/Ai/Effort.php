<?php

namespace App\Domain\Ai;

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
}
