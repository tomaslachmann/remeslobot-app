<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;

/**
 * Ze které ceny se sleva z nabídky počítá a co zmizí, když se sleva ruší (story #47, #2433, #2444). Jedno pravidlo: slevy
 * na totéž se nesčítají, nová sleva nahrazuje slevu, která ještě neodešla; po slevě, kterou zákazník už dostal, jde
 * počítat z ceny před ní i z ceny po ní a vybrat musí řemeslník (`from`; zakladatel 26. 12. 2026: „Zeptat se znovu“).
 * Jen čte; nic nezapisuje a nic neříká.
 */
final class DiscountBases
{
    /** Ceny, které zákazník dostal, před slevou v nich. */
    public const string FROM_ORIGINAL = 'original';

    /** Ceny, které zákazník má teď. */
    public const string FROM_SENT = 'sent';

    /** Ceny z novější verze, kterou zákazník ještě nedostal. */
    public const string FROM_UNSENT = 'unsent';

    /**
     * Ceny, ze kterých jde slevu na `$target` počítat, podle `from`: verze a její obsah, ke kterému se sleva přidá. Je to
     * cena, kterou má zákazník, když v ní sleva na totéž už je (nová sleva pak stojí vedle ní), i cena před ní, a cena
     * neodeslané verze bez slevy na totéž, kterou nese. Když je neodeslaná verze za tutéž cenu jako některá z nich, není
     * to další cena: počítá se z ní, ať její úpravy nezmizí. Verze, ve které cíl slevy není (položka je jen v jiné
     * verzi), mezi cenami není; žádná = slevu není z čeho počítat.
     *
     * @return array<string, array{0: QuoteRevision, 1: QuoteContent}>
     *
     * @throws Rejection když verzi nejde přečíst
     */
    public static function of(Quote $quote, DiscountTarget $target): array
    {
        $latest = $quote->latestRevision();
        $sent = SentQuotes::latest($quote->id);
        if ($sent === null) {
            return self::holding($target, [self::FROM_UNSENT => [$latest, self::without($latest, $target)]]);
        }
        $original = self::without($sent, $target);
        $bases = [
            ...($original == $sent->content() ? [] : [self::FROM_ORIGINAL => [$sent, $original]]),
            self::FROM_SENT => [$sent, $sent->content()],
        ];
        if ($sent->id === $latest->id) {
            return self::holding($target, $bases);
        }
        $unsent = self::without($latest, $target);
        $total = self::total($unsent);
        $same = $total === null ? null : array_find_key($bases, fn (array $base): bool => self::total($base[1]) === $total);

        return self::holding($target, [...$bases, $same ?? self::FROM_UNSENT => [$latest, $unsent]]);
    }

    /**
     * Obsah poslední verze bez slevy na `$target`, kterou řemeslník řekl naposled, a ta sleva; ostatní slevy zůstanou.
     * Sleva z celé nabídky zapsaná před #2444 je v cenách položek a mezi slevami není: bez ní mají položky cenu před ní
     * a sleva je `null`. `null` = nabídka takovou slevu nemá.
     *
     * @return array{0: QuoteContent, 1: AppliedDiscount|null}|null
     *
     * @throws Rejection když verzi nejde přečíst
     */
    public static function removal(QuoteRevision $latest, DiscountTarget $target): ?array
    {
        $content = $latest->content();
        $discounts = $content->discounts ?? [];
        $last = array_key_last(array_filter($discounts, fn (AppliedDiscount $discount): bool => $discount->target == $target));
        if ($last !== null) {
            return [$content->withDiscounts(array_values(array_diff_key($discounts, [$last => true]))), $discounts[$last]];
        }
        $restored = self::without($latest, $target);

        return $restored == $content ? null : [$restored, null];
    }

    /**
     * Obsah verze bez slev na `$target`. Sleva z celé nabídky zapsaná před #2444 je v cenách položek
     * ({@see QuoteRevision::content()}): bez ní mají položky cenu před ní.
     *
     * @throws Rejection když verzi nejde přečíst
     */
    private static function without(QuoteRevision $revision, DiscountTarget $target): QuoteContent
    {
        $content = $revision->content();
        $whole = count($target->scope($content->lines)) === count($content->lines);

        return ($whole ? $revision->content(restored: true) : $content)->without($target);
    }

    /**
     * Jen ceny, ve kterých cíl slevy je.
     *
     * @param  array<string, array{0: QuoteRevision, 1: QuoteContent}>  $bases
     * @return array<string, array{0: QuoteRevision, 1: QuoteContent}>
     */
    private static function holding(DiscountTarget $target, array $bases): array
    {
        return array_filter($bases, fn (array $base): bool => $target->scope($base[1]->lines) !== []);
    }

    /** Celkem z obsahu; `null`, když ho nejde spočítat. */
    private static function total(QuoteContent $content): ?int
    {
        try {
            return $content->totals()->total;
        } catch (Rejection) {
            return null;
        }
    }
}
