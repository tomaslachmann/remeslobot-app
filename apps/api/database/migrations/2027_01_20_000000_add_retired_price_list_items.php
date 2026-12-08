<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vyřazená položka ceníku (#525): stav `retired` místo smazání (ADR 0038). Unikát názvu a jednotky ve firmě platí jen
 * mezi nevyřazenými položkami, takže po vyřazení jde stejnou položku přidat znovu (story #524 UC-5).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table price_list_items drop constraint price_list_items_state_check');
        DB::statement("alter table price_list_items add constraint price_list_items_state_check check (state in ('confirmed', 'unconfirmed', 'retired'))");
        DB::statement('alter table price_list_items drop constraint price_list_items_company_id_name_unit_unique');
        DB::statement("create unique index price_list_items_company_id_name_unit_unique on price_list_items (company_id, name, unit) where state <> 'retired'");
    }

    public function down(): void
    {
        // Starý unikát a CHECK vyřazené položky nesnesou: návrat migrace je smaže, stejně jako by nevznikly.
        DB::statement("delete from price_list_items where state = 'retired'");
        DB::statement('drop index price_list_items_company_id_name_unit_unique');
        DB::statement('alter table price_list_items add constraint price_list_items_company_id_name_unit_unique unique (company_id, name, unit)');
        DB::statement('alter table price_list_items drop constraint price_list_items_state_check');
        DB::statement("alter table price_list_items add constraint price_list_items_state_check check (state in ('confirmed', 'unconfirmed'))");
    }
};
