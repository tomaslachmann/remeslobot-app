<?php

namespace App\Domain\Proposals;

/**
 * Klíč idempotence volání nástroje v tahu parťáka (ADR 0041): číslo kroku odpovědi modelu
 * a pořadí volání v ní. Návrh, který z volání vznikne, nese stejný klíč, takže opakovaný
 * tah druhý návrh nezaloží. Text převedený na odpověď zákazníkovi bez volání nástroje má
 * {@see self::final()}. `tool_call_id` od poskytovatele jen páruje výsledek s voláním.
 */
final class TurnKey
{
    public static function call(string $turnId, int $step, int $index): string
    {
        return "turn:{$turnId}:{$step}:{$index}";
    }

    public static function final(string $turnId): string
    {
        return "turn:{$turnId}:final";
    }

    /** Předání řemeslníkovi, co tah sám nezvládl (záloha tahu). Jedno na tah. */
    public static function handoff(string $turnId): string
    {
        return "turn:{$turnId}:handoff";
    }

    /** Poslední pojistka: předání v jednoduchém tvaru, když se to plné založit nepovedlo. */
    public static function lastResort(string $turnId): string
    {
        return "turn:{$turnId}:handoff:last-resort";
    }

    /**
     * Předání vstupů, na které tah ani nezačal (job vypršel ve frontě, selhal před založením
     * tahu). Jedno na poslední z předaných vstupů.
     */
    public static function inputsHandoff(string $lastInputId): string
    {
        return "inputs:{$lastInputId}:handoff";
    }
}
