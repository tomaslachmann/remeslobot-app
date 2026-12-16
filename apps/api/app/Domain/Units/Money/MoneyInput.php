<?php

namespace App\Domain\Units\Money;

use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Částka, kterou model posílá do nástroje (#2059): jediná definice jednotky vstupu pro celý systém. Model čte částky
 * jen ve tvaru k vyslovení ({@see SpokenAmount}, „380 Kč“) a posílá je zpátky jako číslo v téže jednotce, jak částku
 * čte a říká (380 Kč = 380, 1 200,50 Kč = 1200.5). Mezi čtením a vstupem tak nic nepřepočítává a o řád se nesplete
 * ani jedním směrem. Kód dál počítá v haléřích: převod je jen tady, u vstupu nástroje.
 *
 * Vstup je číslo ze schématu volání, ne text: žádný rozbor zápisu částky (ADR 0041). Desetinné číslo je tu jen na
 * hranici s modelem, modul dokladů ho nezná (ADR 0039).
 */
final class MoneyInput
{
    /** Jednotka vstupu, stejná ve všech polích s částkou. TODO(#746): změna textu pro model bez evalu. */
    public const string UNIT = 'Číslo tak, jak částku čteš a říkáš, bez měny: 380 Kč = 380, 1 200,50 Kč = 1200.5; nejvýš dvě desetinná místa, nikdy v haléřích.';

    /** Rada modelu, když číslo nejde převést na haléře. TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID = 'částka musí být číslo tak, jak ji říkáš (380 Kč = 380, 1 200,50 Kč = 1200.5), nejvýš se dvěma desetinnými místy.';

    /** Za touto mezí by desetinné číslo už nemuselo nést přesné haléře (2^53). */
    private const float LIMIT = 9007199254740991.0;

    /** Odchylka od celých haléřů, kterou má na svědomí jen zápis desetinného čísla (0.29 * 100 = 28.999…). */
    private const float EPSILON = 0.000001;

    /**
     * Schéma pole s částkou: číslo a popis „co to je“ doplněný o jednotku {@see self::UNIT}.
     *
     * @return array{type: 'number', description: string}
     */
    public static function schema(string $meaning): array
    {
        return ['type' => 'number', 'description' => $meaning.' '.self::UNIT];
    }

    /** Haléře z čísla ve vstupu nástroje; `null`, když to číslo není nebo má víc než dvě desetinná místa. */
    public static function hellers(mixed $value): ?int
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $scaled = $value * 100;
        if (! is_finite($scaled) || abs($scaled) > self::LIMIT) {
            return null;
        }
        $hellers = (int) round($scaled);

        return abs($scaled - $hellers) > self::EPSILON ? null : $hellers;
    }
}
