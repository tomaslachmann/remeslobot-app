<?php

namespace App\Support\Text;

/** Částka v haléřích slovy pro člověka: „1 350 Kč“, „12,50 Kč“. Je to jen zápis, nic se nepočítá (ADR 0039). */
final class CzechMoney
{
    public static function format(int $hellers): string
    {
        return self::number($hellers).' Kč';
    }

    /** Částka bez měny: „1 350“, „12,50“. */
    public static function number(int $hellers): string
    {
        $crowns = preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', (string) intdiv($hellers, 100));
        $rest = $hellers % 100;

        return $crowns.($rest === 0 ? '' : sprintf(',%02d', $rest));
    }
}
