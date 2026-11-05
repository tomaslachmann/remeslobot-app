<?php

namespace App\Domain\Documents\Totals;

use OverflowException;

/**
 * Celočíselná aritmetika haléřů: mezivýsledek může přesáhnout `int`, proto `bcmath`. Výsledek,
 * který se do `bigint` nevejde, skončí výjimkou; nikdy se tiše nepřelije do desetinného čísla.
 */
final class ExactAmount
{
    /** `$amount` × `$numerator` / `$denominator` (kladný), half-up od nuly i pro záporné částky. */
    public static function mulDiv(int $amount, int $numerator, int $denominator): int
    {
        $product = bcmul((string) $amount, (string) $numerator, 0);
        $negative = bccomp($product, '0', 0) < 0;
        $magnitude = $negative ? bcmul($product, '-1', 0) : $product;
        // Pro nezáporná čísla je celočíselné dělení zaokrouhlení dolů: ⌊(2p + d) / 2d⌋ je half-up.
        $rounded = bcdiv(bcadd(bcmul($magnitude, '2', 0), (string) $denominator, 0), bcmul((string) $denominator, '2', 0), 0);

        return self::toInt($negative ? bcmul($rounded, '-1', 0) : $rounded);
    }

    /** @param  list<int>  $amounts */
    public static function sum(array $amounts): int
    {
        $sum = '0';
        foreach ($amounts as $amount) {
            $sum = bcadd($sum, (string) $amount, 0);
        }

        return self::toInt($sum);
    }

    public static function subtract(int $amount, int $subtrahend): int
    {
        return self::toInt(bcsub((string) $amount, (string) $subtrahend, 0));
    }

    /** Nejbližší násobek `$unit` (kladný), half-up od nuly. */
    public static function roundToMultiple(int $amount, int $unit): int
    {
        return self::mulDiv(self::mulDiv($amount, 1, $unit), $unit, 1);
    }

    /** @param  numeric-string  $value */
    private static function toInt(string $value): int
    {
        if (bccomp($value, (string) PHP_INT_MAX, 0) > 0 || bccomp($value, (string) PHP_INT_MIN, 0) < 0) {
            throw new OverflowException("Částka {$value} haléřů se nevejde do bigint.");
        }

        return (int) $value;
    }
}
