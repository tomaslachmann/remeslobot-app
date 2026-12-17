<?php

namespace App\Domain\Units\Money;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Částka, kterou model posílá do nástroje (#2059): jedna definice jednotky vstupu. Model čte částky jen ve tvaru
 * k vyslovení ({@see SpokenAmount}, „380 Kč“) a posílá je zpátky jako číslo v téže jednotce, jak částku čte a říká
 * (380 Kč = 380, 1 200,50 Kč = 1200.5). Mezi čtením a vstupem tak nic nepřepočítává a o řád se nesplete ani jedním
 * směrem. Kód dál počítá v nejmenší jednotce měny (haléře, centy): převod je jen tady, u vstupu nástroje.
 *
 * TODO(#2080): náklady mají vstup ještě v haléřích (seznam v `tests/Arch/ModelMoneyTest.php`).
 *
 * Vstup je číslo z volání, ne text: žádný rozbor zápisu částky (ADR 0041). Text místo čísla odmítne už kontrola vstupu
 * proti schématu (`ToolInputStep`); tahle třída je druhá pojistka. Desetinné číslo je tu jen na hranici s modelem, modul dokladů ho nezná (ADR 0039).
 */
final class MoneyInput
{
    /** Jednotka vstupu, stejná ve všech polích s částkou. TODO(#746): změna textu pro model bez evalu. */
    public const string UNIT = 'Částka jako číslo ve stejné jednotce, v jaké ji vidíš a říkáš (u Kč koruny, u cizí měny její jednotka), s desetinnou tečkou a nejvýš dvěma desetinnými místy: 380 Kč → 380, 1 200,50 Kč → 1200.5. Nikdy ne v haléřích: 380 Kč není 38000.';

    /** Rada modelu, když číslo nejde převést. TODO(#746): změna textu pro model bez evalu. */
    public const string INVALID = 'částka musí být číslo, jak ji říkáš (380 Kč → 380, 1 200,50 Kč → 1200.5), nejvýš se dvěma desetinnými místy. Pošli ji znovu takhle; když nevíš, jakou částku řemeslník myslel, zeptej se ho.';

    /**
     * Za touto mezí (10^15 nejmenších jednotek, 10 bilionů Kč) desetinné číslo s haléři už nerozliší sousední haléře:
     * chyba zápisu `x * 100` roste s velikostí čísla a nad mezí by převod mohl tiše vrátit sousední haléř.
     */
    private const float LIMIT = 1.0e15;

    /**
     * Odchylka od celé nejmenší jednotky, kterou má na svědomí jen zápis desetinného čísla (0.29 * 100 = 28.999…), u malých
     * částek; u velkých roste chyba zápisu s velikostí čísla, proto platí i relativní mez ({@see self::minorUnits()}).
     */
    private const float EPSILON = 0.000001;

    /**
     * Schéma pole s částkou: číslo (s `$nullable` i `null`) a popis „co to je“ doplněný o jednotku {@see self::UNIT}.
     *
     * @return array{type: 'number'|list<string>, description: string}
     */
    public static function schema(string $meaning, bool $nullable = false): array
    {
        return ['type' => $nullable ? ['number', 'null'] : 'number', 'description' => $meaning.' '.self::UNIT];
    }

    /**
     * Nejmenší jednotka měny (haléře, centy) z čísla ve vstupu nástroje; `null`, když to není nezáporné číslo s nejvýš
     * dvěma desetinnými místy. Záporná částka do žádného vstupu nástroje nepatří (ceny, platby, náklady, slevy).
     */
    public static function minorUnits(mixed $value): ?int
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $scaled = $value * 100;
        if (! is_finite($scaled) || $scaled < 0 || $scaled > self::LIMIT) {
            return null;
        }
        $minor = (int) round($scaled);

        return abs($scaled - $minor) > max(self::EPSILON, abs($scaled) * PHP_FLOAT_EPSILON * 2) ? null : $minor;
    }

    /**
     * Číslo, jak ho model čte a vrací, z nejmenší jednotky měny: obrácený převod k {@see self::minorUnits()}
     * (38000 → 380, 38050 → 380.5). Jen pro hodnotu, kterou model sám vrátil a vidí ji zpátky (blok diktátu);
     * částku, kterou má říct člověku, dostává k vyslovení ({@see SpokenAmount}).
     */
    public static function number(int $minorUnits): int|float
    {
        return $minorUnits / 100; // PHP dělí celá čísla beze zbytku na celé číslo: 38000 → 380, ne 380.0
    }

    /** Pole `$name` s částkou jako kus JSON schématu skládaného z řetězců (`"amount":{…}`), stejné jako {@see self::schema()}. */
    public static function field(string $name, string $meaning, bool $nullable = false): string
    {
        return json_encode($name, StrictSchema::JSON_FLAGS).':'.json_encode(self::schema($meaning, $nullable), StrictSchema::JSON_FLAGS);
    }
}
