<?php

namespace App\Domain\Documents\Totals;

/**
 * Částka v haléřích, jak ji čte člověk: „8 470 Kč“, „8 470,50 Kč“. Haléře jen když jsou, nic se
 * nezaokrouhluje (zakladatel 10. 11. 2026: „Haléře jen když jsou“).
 *
 * Je to jediný tvar, ve kterém částka jde modelu, když ji má říct člověku (složka, záznamy Šuplíku, výsledky
 * nástrojů): holé haléře model čte jako koruny (#2059, „120 000 Kč“ u faktury na 1 200 Kč). Do nástroje posílá
 * částku jako číslo v téže jednotce, jak ji tady čte (`App\Domain\Units\Money\MoneyInput`).
 */
final class SpokenAmount
{
    /** Značka měny (ISO 4217); neznámá měna zůstane kódem, aby se částka nevydávala za koruny. */
    private const array SYMBOLS = ['CZK' => 'Kč'];

    public static function of(int $amount, string $currency = 'CZK'): string
    {
        return self::number($amount).' '.(self::SYMBOLS[$currency] ?? $currency);
    }

    /**
     * Částka k úhradě ze součtů dokladu nebo verze nabídky (tvar {@see ComputedTotals::toArray()}) s větou o dani
     * („8 470 Kč s DPH“); `null` = součty částku nemají, nebo o dani nejde říct pravdivou větu ({@see TaxNote::kind()}):
     * chybějící údaj u peněz se neřekne, stejně jako chybějící částka. Sdílí ji nabídka i doklad.
     *
     * @param  array<string, mixed>  $totals
     */
    public static function payable(array $totals, string $currency): ?string
    {
        $payable = $totals['payable'] ?? null;
        $taxNote = TaxNote::kind($totals);

        return is_int($payable) && $taxNote !== null ? self::of($payable, $currency).$taxNote->value : null;
    }

    /**
     * Pole `payable` pro model z {@see self::payable()}; bez pravdivé věty o dani klíč chybí (ne `null`, to by model
     * mohl číst jako „nic k úhradě“). Sdílí ho složka i záznamy Šuplíku.
     *
     * @param  array<string, mixed>  $totals
     * @return array{payable?: string}
     */
    public static function payableField(array $totals, string $currency): array
    {
        $payable = self::payable($totals, $currency);

        return $payable === null ? [] : ['payable' => $payable];
    }

    /**
     * Základ, daň a celkem ze součtů (tvar {@see ComputedTotals::toArray()}) ve tvaru k vyslovení, pro detail
     * nabídky a dobropisu v Šuplíku; co součty nemají jako celé číslo, chybí.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, string>
     */
    public static function totals(array $totals, string $currency): array
    {
        $spoken = [];
        foreach (['base', 'vat', 'total'] as $key) {
            if (is_int($totals[$key] ?? null)) {
                $spoken[$key] = self::of($totals[$key], $currency);
            }
        }

        return $spoken;
    }

    /**
     * Pole `$data`, ve kterém jsou částky pod klíči `$keys` ve tvaru k vyslovení; co pod nimi není celé číslo (`null`),
     * a ostatní klíče zůstanou, jak jsou.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $data
     * @param  list<string>  $keys
     * @return array<TKey, mixed>
     */
    public static function fields(array $data, array $keys, string $currency = 'CZK'): array
    {
        foreach ($data as $key => $value) {
            if (is_int($value) && in_array($key, $keys, true)) {
                $data[$key] = self::of($value, $currency);
            }
        }

        return $data;
    }

    /** Jen číslo: „8 470“, „8 470,50“ (dolní mez rozpětí „7 000–9 100 Kč“). */
    public static function number(int $amount): string
    {
        $hellers = abs($amount % 100);

        $crowns = strrev(implode(' ', str_split(strrev((string) abs(intdiv($amount, 100))), 3)));

        return ($amount < 0 ? '-' : '').$crowns.($hellers === 0 ? '' : sprintf(',%02d', $hellers));
    }

    /**
     * Částka k vyslovení v měně, jak ji známe: bez známé měny jen číslo ({@see self::number()}), aby se nevydávala
     * za koruny; neznámá částka `null`. Sdílí ji účtenka a náklady.
     */
    public static function inCurrency(?int $amount, ?string $currency): ?string
    {
        return $amount === null ? null : ($currency === null ? self::number($amount) : self::of($amount, $currency));
    }
}
