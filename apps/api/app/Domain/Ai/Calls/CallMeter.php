<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Prompt;

/**
 * Kdo sleduje útratu volání modelu napříč portem (eval sada: cena běhu a rozpočet). Připojí
 * se na dobu práce přes {@see CallMeters::during()}; záznam volání ho volá u každého volání,
 * ať ho udělal kdokoli (tah parťáka, simulovaný zákazník, soudce).
 */
interface CallMeter
{
    /**
     * Před voláním modelu: smí se volat? Když ne, vyhodí výjimku a model se nezavolá ani
     * nezaznamená (nic se neutratilo).
     */
    public function admit(Prompt $prompt): void;

    /** Po zaznamenání volání: co volání vrátilo a stálo, i když selhalo. */
    public function measured(Prompt $prompt, CallMeasurement $call): void;
}
