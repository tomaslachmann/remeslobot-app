<?php

namespace App\Domain\Assistant\Outgoing;

/**
 * Zástupné místo `{klíč:n}` v textu Báry (`{claim:1}`, `{time:1}`, `{total:2}`; `n` od jedné): jeden tvar pro kontrakt
 * cesty, která místa svého klíče vyplňuje (`ClaimText`), i pro šev odchozího textu, který hlídá, že žádné
 * nezůstalo ({@see OutgoingText}). Místo je strukturovaný identifikátor našeho kontraktu, ne jazyk (ADR 0041).
 */
final class TextPlace
{
    /** Vzor místa s klíčem `$key` (část regexu, výchozí je jakýkoli klíč) bez oddělovačů; skupina je číslo položky. */
    public static function shape(string $key = '[A-Za-z_]+'): string
    {
        return '\{'.$key.':([1-9]\d*)\}';
    }

    /**
     * Co v hotovém textu vypadá jako místo, i když ho kontrakt přesně nezná: ve složených závorkách jediné slovo, za ním
     * nejvýš dvojtečka s číslem nebo jedním písmenem (`{time}`, `{time: 1}`, `{time:0}`, `{claim:n}`, `{čas:1}`). Volnější
     * než {@see shape()}, podle kterého se vyplňuje: tady jde jen o to, aby takový tvar neodešel. Rozhoduje tvar závorky,
     * ne význam slova (ADR 0041). Závorka s víc slovy, výčtem, rozměrem nebo hodinou (`{viz příloha}`, `{120 x 60}`,
     * `{8:00}`) je běžný text a projde; jediné slovo v závorce (`{bílá}`) ne, od nevyplněného místa se tvarem neliší.
     */
    private const string LOOKS_LIKE_PLACE = '\{\s*[\p{L}_][\p{L}\p{M}\p{N}_]*\s*(?::\s*(?:\d+|\p{L})?\s*)?\}';

    /**
     * První místo jakéhokoli klíče, které v hotovém textu `$text` zůstalo nevyplněné, nebo `null`. Kontrakt jedné cesty
     * hlídá jen svůj klíč; místo cizího klíče (`{time:1}` ve `write_customer`, který čas nevyplňuje) pozná až tohle
     * (živá zkouška #2168: zákazník dostal doslova „{time:1}“), i když ho Bára napíše nepřesně.
     */
    public static function unfilled(string $text): ?string
    {
        return preg_match('/'.self::LOOKS_LIKE_PLACE.'/u', $text, $match) === 1 ? $match[0] : null;
    }
}
