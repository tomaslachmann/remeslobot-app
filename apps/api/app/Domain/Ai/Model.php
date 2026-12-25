<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Stream\Event;
use Closure;

/**
 * Port pro jazykový model (šev 3). Který model za ním stojí, určuje jen konfigurace `config/ai.php`;
 * mluví se s ním v kanonickém formátu, tvar API poskytovatele zná jen jeho překladač (ADR 0041).
 *
 * Model nástroje nikdy nespouští: volání nástrojů vrací v odpovědi a o tom, co se s nimi stane,
 * rozhoduje volající (tah parťáka přes doménové akce, ADR 0007 a 0033). Každé volání se zaznamená.
 */
interface Model
{
    /**
     * Jedno volání modelu. Průběh posílá do `$onEvent`, jak přichází (kousky textu, začátek,
     * kousky a konec volání nástroje, nakonec `done` nebo `error`), a vrátí celou odpověď
     * včetně volání nástrojů, spotřeby tokenů a id záznamu volání. Když se spojení přeruší a volání
     * začne znovu, přijde `restarted`: co z odpovědi dosud přišlo, příjemce zahodí.
     *
     * @param  (Closure(Event): void)|null  $onEvent
     *
     * @throws ModelFailed když model nebo poskytovatel selže, nebo když se v tahu nepovede záznam volání
     */
    public function reply(Prompt $prompt, ?Closure $onEvent = null): Reply;

    /**
     * Umí nakonfigurovaný model přemýšlení `$thinking` s úsilím `$effort`? Pro kontrolu režimů
     * při startu aplikace, ne až v prvním volání. `null` úsilí = výchozí úsilí z konfigurace.
     *
     * @throws ModelFailed když model kombinaci neumí (s důvodem), nebo když je chybná konfigurace
     */
    public function assertSupports(Thinking $thinking, ?Effort $effort = null): void;
}
