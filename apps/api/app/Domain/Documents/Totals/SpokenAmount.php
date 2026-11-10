<?php

namespace App\Domain\Documents\Totals;

/**
 * Částka v haléřích, jak ji čte člověk: „8 470 Kč“, „8 470,50 Kč“. Haléře jen když jsou, nic se
 * nezaokrouhluje (zakladatel 10. 11. 2026: „Haléře jen když jsou“).
 */
final class SpokenAmount
{
    /** Značka měny (ISO 4217); neznámá měna zůstane kódem, aby se částka nevydávala za koruny. */
    private const array SYMBOLS = ['CZK' => 'Kč'];

    public static function of(int $amount, string $currency = 'CZK'): string
    {
        return self::number($amount).' '.(self::SYMBOLS[$currency] ?? $currency);
    }

    /** Jen číslo: „8 470“, „8 470,50“ (dolní mez rozpětí „7 000–9 100 Kč“). */
    public static function number(int $amount): string
    {
        $hellers = abs($amount % 100);

        $crowns = strrev(implode(' ', str_split(strrev((string) abs(intdiv($amount, 100))), 3)));

        return ($amount < 0 ? '-' : '').$crowns.($hellers === 0 ? '' : sprintf(',%02d', $hellers));
    }
}
