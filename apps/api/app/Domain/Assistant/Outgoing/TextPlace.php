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
     * První místo jakéhokoli klíče, které v hotovém textu `$text` zůstalo nevyplněné, nebo `null`. Kontrakt jedné cesty
     * hlídá jen svůj klíč; místo cizího klíče (`{time:1}` ve `write_customer`, který čas nevyplňuje) pozná až tohle
     * (živá zkouška #2168: zákazník dostal doslova „{time:1}“).
     */
    public static function unfilled(string $text): ?string
    {
        return preg_match('/'.self::shape().'/', $text, $match) === 1 ? $match[0] : null;
    }
}
