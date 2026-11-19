<?php

namespace App\Domain\Assistant\Charset;

/**
 * Kontrola znakové sady textu od modelu (#1209, zakladatel 18. a 19. 11. 2026: „Kód zkontroluje písmo,
 * model přepíše“): Haiku občas napíše do české věty písmeno azbuky („Dělаš“ s azbukovým „а“). Hledá se jen
 * skript Unicode (`\p{Cyrillic}`), žádný slovník ani význam věty (ADR 0041: strukturovaná kontrola je
 * dovolená). Nález se vrací modelu k přepsání; co se s ním stane dál, řeší místa, která kontrolu volají:
 * krok brány pro volání nástrojů ({@see Gate\Charset\CharsetStep}) a konec tahu pro odpověď bez nástroje.
 */
final class Cyrillic
{
    /** Výtka pro model; `%s` je první slovo s azbukou, ať ho model v textu najde (vypadá jako latinka). */
    public const string REBUKE = 'Text obsahuje písmena azbuky („%s“), třeba místo latinky. Napiš ho znovu, vlastními slovy a jen latinkou s českou diakritikou.';

    /** První slovo, které obsahuje azbuku, nebo `null`: text je bez ní (i text, který není UTF-8). */
    public static function in(string $text): ?string
    {
        return preg_match('/[^\s]*\p{Cyrillic}[^\s]*/u', $text, $match) === 1 ? $match[0] : null;
    }

    /** První slovo s azbukou v kterékoli textové hodnotě JSON vstupu nástroje (klíče schématu se nekontrolují). */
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
