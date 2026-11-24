<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Sazba čísel na tištěném dokladu (#1449): částka, množství, sazba a datum se nezlomí na konci řádku a záporné
 * číslo má typografické minus jako jinde v aplikaci. Čísla skládají existující formátovače ({@see SpokenAmount},
 * `Quantity::spoken()`); ty zůstávají v ASCII, protože jejich text čte model a znají ho testy jiných modulů.
 */
final class Typeset
{
    /** Nezlomitelná mezera (U+00A0): mezi tisíci, před „Kč“, v datu a v PSČ. */
    public const string SPACE = "\u{00A0}";

    /** Typografické minus (U+2212). */
    public const string MINUS = "\u{2212}";

    /** Číselný údaj („-1 000,50 Kč“, „5. 11. 2026“, „21 %“) se nezlomitelnými mezerami a s „−“. */
    public static function number(string $spoken): string
    {
        return str_replace([' ', '-'], [self::SPACE, self::MINUS], $spoken);
    }
}
