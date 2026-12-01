<?php

namespace App\Domain\PriceList\Uses;

use App\Domain\Documents\PriceListUses\IssuedPriceListUses;
use App\Domain\Quotes\SentQuotes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Kolikrát byla položka ceníku použita: v odeslaných nabídkách (`quotes_count` celé položky, #1295) a k tomu
 * ve vystavených dokladech („použito N×“ v řádku Šuplíku Ceník, #1553), pro čtenáře ceníku. Koncepty se nepočítají. Vždy jedním
 * dotazem pro všechny položky, ve firmě z `CompanyContext::run()` volajícího (RLS): položku jiné firmy dotaz nevidí.
 */
final class PriceListUses
{
    /**
     * V kolika odeslaných nabídkách a vystavených dokladech dohromady je položka.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int> podle ID položky ceníku; položka bez použití ve výsledku není
     */
    public static function of(array $itemIds): array
    {
        // ID nabídek i dokladů jsou UUID, takže `distinct` přes obě tabulky nic nesloučí.
        return $itemIds === [] ? [] : self::counted(SentQuotes::priceListUseRows($itemIds)->unionAll(IssuedPriceListUses::rows($itemIds)));
    }

    /**
     * V kolika odeslaných nabídkách je položka.
     *
     * @param  list<string>  $itemIds
     * @return array<string, int> podle ID položky ceníku; položka bez použití ve výsledku není
     */
    public static function inQuotes(array $itemIds): array
    {
        return $itemIds === [] ? [] : self::counted(SentQuotes::priceListUseRows($itemIds));
    }

    /**
     * @param  Builder  $uses  řádky `price_list_item_id` a `used_in`
     * @return array<string, int>
     */
    private static function counted(Builder $uses): array
    {
        /** @var list<object{price_list_item_id: string, uses: int}> $rows */
        $rows = DB::query()->fromSub($uses, 'uses')
            ->groupBy('price_list_item_id')
            ->selectRaw('price_list_item_id, count(distinct used_in)::integer as uses')
            ->get()
            ->all();

        return array_column($rows, 'uses', 'price_list_item_id');
    }
}
