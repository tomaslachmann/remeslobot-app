<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Položka nabídky se sestaví a ocení stejně jako položka konceptu faktury (#1528): nese příznak, že její sazba DPH
 * je jen odhad (jako `document_lines`, #1487), a řečená cena u položky ceníku smí nést odkaz na položku ceníku (#1224).
 * Verzi s odhadem `SendQuote` neodešle; odhadnout jde jen sazbu, která na položce je. Dosavadní položky odhad nemají.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table quote_lines add column vat_estimated boolean not null default false');
        DB::statement('alter table quote_lines add constraint quote_lines_vat_estimated_check check (not vat_estimated or vat_code is not null)');
        DB::statement('alter table quote_lines drop constraint quote_lines_price_list_item_check');
        DB::statement("alter table quote_lines add constraint quote_lines_price_list_item_check check (price_list_item_id is null or origin in ('price_list', 'said'))");
    }

    public function down(): void
    {
        DB::statement('alter table quote_lines drop constraint quote_lines_price_list_item_check');
        // Starý CHECK pouští odkaz na ceník jen u původu `price_list`: řečená cena o odkaz přijde. Odeslané položky
        // zamyká trigger, proto se na dobu úpravy vypne (vlastník tabulky, jen při návratu migrace).
        DB::statement('alter table quote_lines disable trigger quote_line_immutable');
        DB::statement("update quote_lines set price_list_item_id = null where origin <> 'price_list' and price_list_item_id is not null");
        DB::statement('alter table quote_lines enable trigger quote_line_immutable');
        DB::statement("alter table quote_lines add constraint quote_lines_price_list_item_check check (price_list_item_id is null or origin = 'price_list')");
        DB::statement('alter table quote_lines drop constraint quote_lines_vat_estimated_check');
        DB::statement('alter table quote_lines drop column vat_estimated');
    }
};
