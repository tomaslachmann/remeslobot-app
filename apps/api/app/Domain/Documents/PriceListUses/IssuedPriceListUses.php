<?php

namespace App\Domain\Documents\PriceListUses;

use App\Domain\Documents\Document;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Použití položek ceníku ve vystavených dokladech pro čtenáře ceníku (#1553), ve firmě z `CompanyContext::run()`
 * volajícího (RLS). Koncept se nepočítá. Doklad, který jiný opravuje (dobropis), se nepočítá taky: položku nese
 * po opravované faktuře, nové použití to není. Pozná se podle odkazu na opravovaný doklad, ne podle typu.
 */
final class IssuedPriceListUses
{
    /**
     * Řádky `price_list_item_id` a `used_in` (ID dokladu; doklad s položkou víckrát je tu víckrát, počítá se
     * `distinct`). Jen dotaz, ať ho čtenář ceníku složí s použitími v nabídkách do jednoho dotazu.
     *
     * @param  list<string>  $itemIds
     */
    public static function rows(array $itemIds): Builder
    {
        return DB::table('document_lines')
            ->join('documents', fn (JoinClause $join) => $join->on('documents.company_id', '=', 'document_lines.company_id')
                ->on('documents.id', '=', 'document_lines.document_id'))
            ->where('documents.state', Document::ISSUED)
            ->whereNull('documents.original_document_id')
            ->whereIn('document_lines.price_list_item_id', $itemIds)
            ->select('document_lines.price_list_item_id', 'documents.id as used_in');
    }
}
