<?php

namespace App\Domain\Ai;

/**
 * Kontrola znakové sady textu od modelu (#1209, zakladatel 18. a 19. 11. 2026: „Kód zkontroluje písmo,
 * model přepíše“, „nejlehci bude overovat chary jestli jsou z latinky“): Haiku občas napíše do české věty
 * písmeno azbuky („Dělаš“ s azbukovým „а“). Každé písmeno musí být ze skriptu Latin (včetně české diakritiky);
 * písmena jiného skriptu (azbuka, čínština, řečtina…) neprojdou. Číslice, interpunkce, mezery a symboly
 * (skript Common a Inherited: „“ – € ° % a emoji) projdou. Jde jen o skript Unicode, žádný slovník ani význam
 * věty (ADR 0041: strukturovaná kontrola je dovolená). Nález se vrací modelu k přepsání; co se s ním stane dál, řeší
 * místa, která kontrolu volají: krok brány pro volání nástrojů ({@see \App\Domain\Assistant\Gate\Charset\CharsetStep}),
 * konec tahu pro odpověď bez nástroje a {@see Reply::outputText()} pro volání modelu mimo tah (věta o změnách, shrnutí
 * rozhovoru): text s jiným písmem je tam nepoužitelný a platí záloha volajícího.
 */
final class LatinOnly
{
    /** Výtka pro model; `%s` je první slovo s nalezeným znakem, ať ho model v textu najde (azbuka vypadá jako latinka). */
    public const string REBUKE = 'Text obsahuje znaky mimo latinku („%s“), třeba písmena azbuky, která vypadají jako latinka. Jednotky a značky (třeba Ω nebo π) piš latinkou slovy, třeba „ohm“ nebo „pí“. Napiš text znovu, vlastními slovy a jen latinkou s českou diakritikou.';

    /** Co se vrátí, když text nejde přečíst jako UTF-8: neprojde (fail-closed). */
    public const string UNREADABLE = 'neplatný zápis znaků';

    /**
     * První slovo s písmenem mimo latinku, nebo `null`: text je celý v latince. Cizí znak se hledá jednoduchým
     * průchodem a slovo se vytáhne až od jeho pozice (lineárně); text, který regex nepřečte (neplatné UTF-8,
     * vyčerpaný limit), neprojde.
     */
    public static function in(string $text): ?string
    {
        $found = preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $text, $match, PREG_OFFSET_CAPTURE);
        if ($found === false) {
            return self::UNREADABLE;
        }
        if ($found === 0) {
            return null;
        }
        $offset = $match[0][1];
        $start = 0;
        foreach ([" ", "\n", "\t", "\r"] as $space) {
            $at = strrpos(substr($text, 0, $offset), $space);
            $start = $at === false ? $start : max($start, $at + 1);
        }
        preg_match('/^\S*/u', substr($text, $offset), $tail);

        return substr($text, $start, $offset - $start).($tail[0] ?? '');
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
