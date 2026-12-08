<?php

namespace App\Domain\PriceList\Check;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use Illuminate\Support\Str;

/**
 * Kontrola ceny proti ceníku při přijetí hotového bloku (#99): jediné místo, kde se ceny, které řemeslník viděl
 * v náhledu, porovnávají s ceníkem. Volat ji má akce, která blok přijímá; nekopíruje se po akcích. Dnes ji v produkci
 * nikdo nevolá: vystavení faktury bere ceny z konceptu, které řemeslník viděl, a #99 u něj nenastává (#1488).
 * TODO(#51): volá ji převzetí bloku faktury do konceptu, před zápisem položek (`ReviseInvoiceDraft`).
 *
 * Když se ceník mezi náhledem a přijetím změnil, nic se potichu nepřepočítá: akce skončí otázkou řemeslníkovi
 * a doklad ani nabídka nevzniknou. Otázka je vždy, i u nižší ceny a u nepotvrzené položky (zakladatel
 * 5. 11. 2026: „Vždy otázka (Recommended)“); pásmo věrohodnosti se nepoužívá. Položka, která v ceníku není,
 * je „zastaralé“ (ADR 0038): odmítnutí `stale_price_list_item` jako `stale_version` u návrhu „Změň ceník“, ne
 * konflikt verze, protože ten patří jen akci s očekávanou verzí (`Result::rejectionCode()`).
 */
final class PriceListCheck
{
    /** Kód odmítnutí s otázkou; v datech `changes` s cenou z náhledu a cenou ceníku každé položky. */
    public const string CHANGED = 'price_list_changed';

    /** Kód odmítnutí „zastaralé“: položka z náhledu v ceníku firmy není; v datech její `item_id`, jak ho nesl řádek. */
    public const string STALE = 'stale_price_list_item';

    /**
     * Platí ceny z náhledu pořád? Čte ceník firmy z kontextu. Zastaralá položka má přednost před otázkou: řádky se
     * berou v pořadí bloku a první položka mimo ceník kontrolu ukončí. Uvnitř transakce akce drží položky sdíleným zámkem,
     * takže se cena mezi kontrolou a zápisem dokladu nezmění.
     *
     * @param  list<PreviewedPrice>  $previewed  ceny řádků s položkou ceníku
     *
     * @throws Rejection `stale_price_list_item`, když položka v ceníku není nebo je vyřazená; `price_list_changed`, když se cena liší
     *                   nebo položka není potvrzená
     */
    public static function assertCurrent(array $previewed): void
    {
        $ids = array_values(array_unique(array_map(fn (PreviewedPrice $price) => $price->itemId, $previewed)));
        $known = array_values(array_filter($ids, Str::isUuid(...)));
        /** @var array<string, PriceListItem> $items */
        // Vyřazená položka (#525) v ceníku už není, stejně jako smazaná.
        $items = $known === [] ? [] : PriceListItem::query()->whereIn('id', $known)->where('state', '!=', PriceListItemState::Retired)
            ->orderBy('id')->sharedLock()->get()->keyBy('id')->all();
        $changed = [];

        foreach ($previewed as $price) {
            $item = $items[$price->itemId] ?? throw new Rejection(self::STALE, 'Ceník se mezitím změnil: položka už v něm není.', ['item_id' => $price->itemId]);

            // TODO(#525): po úpravě potvrzené položky se může změnit i jednotka nebo sazba DPH při stejné ceně; náhled
            // drží jen cenu, takže takový blok kontrola jako změněný nepozná. Doplnit, až přijetí bloku dostane živou cestu.
            if (! self::confirmed($item) || $item->unit_price !== $price->unitPrice) {
                $changed[$item->id.':'.$price->unitPrice] = $price;
            }
        }
        $changed = array_values($changed);

        if ($changed !== []) {
            throw new Rejection(self::CHANGED, self::question($changed, $items), ['changes' => array_map(fn (PreviewedPrice $price) => [
                'item_id' => $price->itemId,
                'previewed_unit_price' => $price->unitPrice,
                'unit_price' => $items[$price->itemId]->unit_price,
                'confirmed' => self::confirmed($items[$price->itemId]),
            ], $changed)]);
        }
    }

    private static function confirmed(PriceListItem $item): bool
    {
        return $item->state === PriceListItemState::Confirmed;
    }

    /**
     * „Ceník se změnil: Pokládka vinylu 350 → 380 Kč/m². Počítat novou cenou?“; nepotvrzené položky vlastní větou.
     *
     * @param  list<PreviewedPrice>  $changed
     * @param  array<string, PriceListItem>  $items
     */
    private static function question(array $changed, array $items): string
    {
        $moved = [];
        $unconfirmed = [];

        foreach ($changed as $price) {
            $item = $items[$price->itemId];

            if (self::confirmed($item)) {
                $moved[] = sprintf('%s %s → %s', $item->name, SpokenAmount::number($price->unitPrice), $item->spokenUnitPrice());
            } else {
                $unconfirmed[] = sprintf('%s %s', $item->name, $item->spokenUnitPrice());
            }
        }

        return implode(' ', [
            ...($moved === [] ? [] : ['Ceník se změnil: '.implode(', ', $moved).'.']),
            ...($unconfirmed === [] ? [] : ['V ceníku není potvrzené: '.implode(', ', $unconfirmed).'.']),
            $unconfirmed === [] ? 'Počítat novou cenou?' : 'Počítat i tak?',
        ]);
    }
}
