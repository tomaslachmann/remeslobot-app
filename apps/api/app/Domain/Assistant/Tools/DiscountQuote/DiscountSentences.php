<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use LogicException;

/**
 * Co Bára po `discount_quote` dostane o částkách (story #47, #2433, #2444): věta o připravené verzi se slevou nebo bez
 * zrušené slevy a výběr z cen, ze kterých jde slevu počítat. Všechno čte z uložených verzí, takže obnovený tah řekne
 * totéž. Nic nezapisuje a o tom, co se zapíše, nerozhoduje. TODO(#746): texty pro model jsou bez evalu.
 */
final class DiscountSentences
{
    /** Sleva, částka před ní (po slevách řečených dřív) a po ní. */
    public const string READY = 'Nová verze nabídky se slevou %s je připravená: místo %s teď %s. Zákazníkovi ještě neodešla.';

    /** Totéž u nabídky, o jejíž částce nejde říct pravdivou větu ({@see QuoteRevision::spokenPayable()}). */
    public const string READY_UNPRICED = 'Nová verze nabídky se slevou %s je připravená. Zákazníkovi ještě neodešla.';

    /** Částka nabídky bez zrušené slevy. */
    public const string REMOVED = 'Nová verze nabídky bez té slevy je připravená: teď %s. Zákazníkovi ještě neodešla.';

    public const string REMOVED_UNPRICED = 'Nová verze nabídky bez té slevy je připravená. Zákazníkovi ještě neodešla.';

    /** Zrušená sleva, kterou zákazník v odeslané nabídce už má. */
    public const string REMOVED_SENT = ' Zákazník ale v nabídce, kterou má, slevu %s už dostal a s touhle verzí o ni přijde. Řekni to řemeslníkovi, než ji pošleš.';

    public const string WHICH = DiscountQuoteTool::NOT_WRITTEN.'jde počítat z víc cen a vybrat musí řemeslník. Řekni mu výsledné částky, zeptej se, kterou myslel, a pak to pošli znovu s from.%s';

    /**
     * Podle `from`: sleva i s položkou, na kterou v té verzi je, částka před slevou a po ní.
     */
    public const array BASES = [
        DiscountBases::FROM_ORIGINAL => ' original: sleva %s z ceny před slevou, kterou zákazník už dostal (%s), vyjde %s.',
        DiscountBases::FROM_SENT => ' sent: sleva %s z ceny, kterou má zákazník teď (%s), vyjde %s.',
        DiscountBases::FROM_UNSENT => ' unsent: sleva %s z novější verze, kterou zákazník ještě nedostal (%s), vyjde %s.',
    ];

    public const string EDITS_LOST = ' Úpravy v té novější verzi zůstanou jen s unsent, jinak zmizí; řekni mu to.';

    /** Místo částky u ceny, která je menší než sleva. */
    private const string BELOW_ZERO = 'míň než nula, z téhle ceny to nejde';

    /** Částka, o které nejde říct pravdivou větu. */
    private const string UNPRICED = 'částku neznám';

    /**
     * Věta o připravené poslední verzi `$revision`: po nové slevě (ta je mezi slevami verze poslední) sleva, částka před
     * ní a po ní; po zrušení slevy částka bez ní a jestli zákazník zrušenou slevu už dostal.
     */
    public static function prepared(QuoteRevision $revision, bool $removed): string
    {
        $after = $revision->spokenPayable();
        if ($removed) {
            return ($after === null ? self::REMOVED_UNPRICED : sprintf(self::REMOVED, $after)).self::removedSent($revision);
        }
        $discounts = $revision->discounts();
        $discount = (end($discounts) ?: throw new LogicException('Zapsaná verze slevu nenese.'))->spoken(self::items($revision));
        $before = self::beforeLast($revision);

        return $before === null || $after === null ? sprintf(self::READY_UNPRICED, $discount) : sprintf(self::READY, $discount, $before, $after);
    }

    /**
     * Není jasné, ze které ceny: řemeslník dostane částky ze všech a u slevy na položku i její název v každé verzi.
     *
     * @param  non-empty-array<string, array{0: QuoteRevision, 1: QuoteContent}>  $bases
     */
    public static function which(array $bases, AppliedDiscount $discount): string
    {
        $said = '';
        foreach ($bases as $from => [, $base]) {
            $said .= sprintf(self::BASES[$from], $discount->spoken($base->lines), self::spoken($base), self::spoken($base->withDiscount($discount)));
        }

        return sprintf(self::WHICH, $said.(isset($bases[DiscountBases::FROM_UNSENT]) ? self::EDITS_LOST : ''));
    }

    /** Částka verze před slevou, kterou nese jako poslední, k vyslovení; `null`, když ji říct nejde. */
    private static function beforeLast(QuoteRevision $revision): ?string
    {
        try {
            $content = $revision->content();

            return SpokenAmount::payable($content->withDiscounts(array_slice($content->discounts ?? [], 0, -1))->totals()->toArray(), $revision->currency);
        } catch (Rejection) {
            return null;
        }
    }

    /** Věta o slevách, které zákazník v odeslané verzi má a poslední verze `$revision` je nenese; nic, když takové nejsou. */
    private static function removedSent(QuoteRevision $revision): string
    {
        $sent = SentQuotes::latest($revision->quote_id);
        $kept = $revision->discounts();
        $gone = [];
        foreach ($sent?->discounts() ?? [] as $discount) {
            $found = array_search($discount, $kept, false);
            if ($found === false) {
                $gone[] = $discount->spoken(self::items($sent ?? $revision));
            } else {
                unset($kept[$found]);
            }
        }

        return $gone === [] ? '' : sprintf(self::REMOVED_SENT, implode('; ', $gone));
    }

    /**
     * Položky verze, podle kterých se sleva na položku jmenuje; žádné, když verzi nejde přečíst.
     *
     * @return list<QuoteLine>
     */
    private static function items(QuoteRevision $revision): array
    {
        try {
            return $revision->content()->lines;
        } catch (Rejection) {
            return [];
        }
    }

    /** Částka obsahu k vyslovení, nebo proč ji říct nejde. */
    private static function spoken(QuoteContent $content): string
    {
        try {
            return SpokenAmount::payable($content->totals()->toArray(), 'CZK') ?? self::UNPRICED;
        } catch (Rejection $rejection) {
            return $rejection->reasonCode === Discount::OVER_PRICE ? self::BELOW_ZERO : self::UNPRICED;
        }
    }
}
