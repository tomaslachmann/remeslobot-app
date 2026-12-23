<?php

namespace App\Domain\Proposals;

/**
 * Klíč idempotence volání nástroje v tahu parťáka (ADR 0041): číslo kroku odpovědi modelu
 * a pořadí volání v ní. Návrh, který z volání vznikne, nese stejný klíč, takže opakovaný
 * tah druhý návrh nezaloží. Text převedený na odpověď zákazníkovi bez volání nástroje má
 * {@see self::final()}. `tool_call_id` od poskytovatele jen páruje výsledek s voláním.
 */
final class TurnKey
{
    /** Začátek klíčů všeho, co vzniklo v tahu: odpovědi, šablony i návrhy. */
    public static function ofTurn(string $turnId): string
    {
        return "turn:{$turnId}:";
    }

    /** Tah, ze kterého klíč pochází; `null`, když je klíč odjinud. */
    public static function turnId(string $key): ?string
    {
        $parts = explode(':', $key, 3);

        return count($parts) === 3 && $parts[0] === 'turn' ? $parts[1] : null;
    }

    public static function call(string $turnId, int $step, int $index): string
    {
        return self::ofTurn($turnId)."{$step}:{$index}";
    }

    /** Zpráva řemeslníkovi z volání: akce provedená s povolenou oblastí (#212), nová poptávka (#445), `waiting_for` (#397). */
    public static function notice(string $callKey): string
    {
        return "{$callKey}:notice";
    }

    /** Klíč volání, ze kterého je zpráva řemeslníkovi pod klíčem `$noticeKey` ({@see self::notice()}); `null`, když z volání není. */
    public static function noticedCall(string $noticeKey): ?string
    {
        $suffix = self::notice('');

        return str_ends_with($noticeKey, $suffix) && $noticeKey !== $suffix ? substr($noticeKey, 0, -strlen($suffix)) : null;
    }

    /** Otázka řemeslníkovi z volání, které provedlo i jinou akci (podržení termínu, #345). */
    public static function question(string $callKey): string
    {
        return "{$callKey}:question";
    }

    /** Poptávka, kterou volání založilo před svou akcí (nástroj podržení, #345 G5). */
    public static function enquiry(string $callKey): string
    {
        return "{$callKey}:enquiry";
    }

    /** Místo realizace, které volání ukládá k zakázce, kterou samo založilo (zakázka z věty řemeslníka, #1573). */
    public static function jobSite(string $callKey): string
    {
        return "{$callKey}:site";
    }

    /** Zápis poptávky, který volání ukládá k zakázce, kterou samo založilo (#1573). */
    public static function brief(string $callKey): string
    {
        return "{$callKey}:brief";
    }

    /**
     * Uložení adresy s nabídkou míst z geocodingu (#866). Nabídka se po obnově tahu může lišit,
     * proto klíč nese její otisk: stejná nabídka se přehraje, jiná je nové uložení.
     */
    public static function offer(string $callKey, string $fingerprint): string
    {
        return "{$callKey}:offer:{$fingerprint}";
    }

    /**
     * Šablona zákazníkovi k odpovědi z volání, která čeká na kartě schválení (#630): klíč volání
     * nese karta sama.
     */
    public static function pending(string $callKey): string
    {
        return "{$callKey}:pending";
    }

    /**
     * Šablona zákazníkovi, kterou volání posílá místo odpovědi (šablona předání u samotného tvrzení
     * `handoff`, #1069): vlastní klíč volání, ne klíč zálohy tahu ({@see self::final()}).
     */
    public static function template(string $callKey): string
    {
        return "{$callKey}:template";
    }

    public static function final(string $turnId): string
    {
        return self::ofTurn($turnId).'final';
    }

    /** Předání řemeslníkovi, co tah sám nezvládl (záloha tahu). Jedno na tah. */
    public static function handoff(string $turnId): string
    {
        return self::ofTurn($turnId).'handoff';
    }

    /** Oznámení řemeslníkovi, že tah čeká na model, který neodpovídá (#83). Jedno na tah. */
    public static function outage(string $turnId): string
    {
        return self::ofTurn($turnId).'outage';
    }

    /** Poslední pojistka: předání v jednoduchém tvaru, když se to plné založit nepovedlo. */
    public static function lastResort(string $turnId): string
    {
        return self::ofTurn($turnId).'handoff:last-resort';
    }
}
