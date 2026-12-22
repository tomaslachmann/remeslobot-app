<?php

namespace App\Domain\PriceList\Photos;

use App\Domain\PriceList\PriceListItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class PriceListEntries
{
    /**
     * Jen pro čtení v Šuplíku. Neúplný řádek zůstane v podkladu fotky, takže z něj nejde
     * vystavit doklad ani ho potvrdit. Společný dotaz drží stránkování, hledání i filtr stavu.
     *
     * @return Builder<PriceListItem>
     */
    public static function withUnreadable(): Builder
    {
        $items = DB::table('price_list_items')->selectRaw('id, company_id, name, unit, unit_price, currency, vat_code, state, origin, created_at, null::text as note');
        $drafts = DB::table('price_list_photos')->crossJoin(DB::raw('lateral jsonb_array_elements(lines) with ordinality as draft(line, position)'))
            ->whereRaw("line->>'note' is not null")
            ->selectRaw(<<<'SQL'
                (line->>'id')::uuid, company_id, coalesce(line->>'name', 'Řádek ' || position),
                line->>'unit', (line->>'unit_price')::bigint, 'CZK', null, line->>'state', 'photo', created_at, line->>'note'
                SQL);

        return PriceListItem::query()->fromSub($items->unionAll($drafts), 'price_list_items');
    }
}
