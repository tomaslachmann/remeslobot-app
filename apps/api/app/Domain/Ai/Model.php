<?php

namespace App\Domain\Ai;

use Closure;

/**
 * Port pro jazykový model (šev 3). Který model za ním stojí, určuje jen konfigurace `config/ai.php`.
 *
 * Model nástroje nikdy nespouští: volání nástrojů vrací v odpovědi a o tom, co se s nimi stane,
 * rozhoduje volající (tah parťáka přes doménové akce, ADR 0007 a 0033). Každé volání se zaznamená.
 */
interface Model
{
    /**
     * Jedno volání modelu. Text odpovědi posílá průběžně do `$onText`, jak přichází,
     * a nakonec vrátí celou odpověď včetně volání nástrojů a spotřeby tokenů.
     *
     * @param  (Closure(string): void)|null  $onText
     *
     * @throws ModelFailed když model nebo poskytovatel selže
     */
    public function reply(Prompt $prompt, ?Closure $onText = null): Reply;
}
