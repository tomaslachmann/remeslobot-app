<?php

namespace App\Domain\Assistant\Charset;

/**
 * Kontrola znakové sady textu od modelu (#1209, zakladatel 18. a 19. 11. 2026: „Kód zkontroluje písmo,
 * model přepíše“, „nejlehci bude overovat chary jestli jsou z latinky“): Haiku občas napíše do české věty
 * písmeno azbuky („Dělаš“ s azbukovým „а“). Každé písmeno musí být ze skriptu Latin (včetně české diakritiky);
 * písmena jiného skriptu (azbuka, čínština, řečtina…) neprojdou. Číslice, interpunkce, mezery a symboly
 * (skript Common a Inherited: „“ – € ° % a emoji) projdou. Jde jen o skript Unicode, žádný slovník ani význam
 * věty (ADR 0041: strukturovaná kontrola je dovolená). Nález se vrací modelu k přepsání; co se s ním stane dál, řeší místa, která kontrolu volají:
 * krok brány pro volání nástrojů ({@see Gate\Charset\CharsetStep}) a konec tahu pro odpověď bez nástroje.
 */
final class LatinOnly
{
    /** Výtka pro model; `%s` je první slovo s azbukou, ať ho model v textu najde (vypadá jako latinka). */
    public const string REBUKE = 'Text obsahuje znaky mimo latinku („%s“), třeba písmena azbuky, která vypadají jako latinka. Napiš ho znovu, vlastními slovy a jen latinkou s českou diakritikou.';

    /** První slovo s písmenem mimo latinku, nebo `null`: text je celý v latince (i text, který není UTF-8). */
    public static function in(string $text): ?string
    {
        return preg_match('/\S*[^\p{Latin}\p{Common}\p{Inherited}]\S*/u', $text, $match) === 1 ? $match[0] : null;
    }

    /** První slovo s písmenem mimo latinku v kterékoli textové hodnotě JSON vstupu nástroje (klíče schématu se nekontrolují). */
    public static function inJson(string $json): ?string
    {
        $found = null;
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return null;
        }
        array_walk_recursive($decoded, function (mixed $value) use (&$found): void {
            if ($found === null && is_string($value)) {
                $found = self::in($value);
            }
        });

        return $found;
    }

    /** Výtka pro model s nalezeným slovem. */
    public static function rebuke(string $word): string
    {
        return sprintf(self::REBUKE, $word);
    }
}
