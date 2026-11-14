<?php

namespace App\Domain\Ai;

/**
 * Smí model v odpovědi volat nástroje z promptu ({@see Prompt::$toolUse})? Nástroje v requestu zůstávají
 * i při {@see self::None}: rozhovor s voláním nástrojů je bez jejich definic neplatný a jejich odebrání
 * by změnilo prefix cache (vynucená odpověď na konci tahu, návrh §1.3). Jak to vyjádřit v API, ví překladač.
 */
enum ToolUse: string
{
    /** Model sám rozhodne, jestli nástroj zavolá. */
    case Auto = 'auto';

    /** Model nástroj nezavolá, odpoví bez něj. */
    case None = 'none';
}
