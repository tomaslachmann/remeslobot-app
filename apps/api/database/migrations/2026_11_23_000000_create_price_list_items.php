<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Položky ceníku (CONTEXT: Položka ceníku, datový model §7, #25). Cena je v haléřích s měnou
 * (ADR 0039). Základ ceny a kód sazby hlídá akce proti registru a `vat_rates`, CHECK jen tvar.
 * Stav, původ a jednotka mají CHECK se zmrazeným seznamem (soulad s kódem hlídá test).
 *
 * TODO(#294): `use_count` z datového modelu přibude s počtem použití, dnes ho nikdo nepočítá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_list_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->text('name');
            $table->string('unit', 16);
            $table->bigInteger('unit_price');
            $table->char('currency', 3);
            $table->string('price_basis', 32);
            $table->string('vat_code', 32)->nullable();
            $table->string('state', 16);
            $table->string('origin', 16);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            // Kontext diktátu: potvrzené položky, naposledy změněné napřed.
            $table->index(['company_id', 'state', 'updated_at']);
        });
        $name = Named::PATTERN;
        DB::statement("alter table price_list_items add constraint price_list_items_name_check check (btrim(name) <> '' and char_length(name) <= 200)");
        DB::statement("alter table price_list_items add constraint price_list_items_unit_check check (unit in ('metre', 'square_metre', 'cubic_metre', 'piece', 'package', 'hour', 'day', 'kilogram', 'tonne', 'litre', 'lump_sum', 'kilometre', 'set', 'roll'))");
        DB::statement('alter table price_list_items add constraint price_list_items_unit_price_check check (unit_price > 0)');
        DB::statement("alter table price_list_items add constraint price_list_items_currency_check check (currency = 'CZK')");
        DB::statement("alter table price_list_items add constraint price_list_items_price_basis_check check (price_basis ~ '{$name}')");
        DB::statement("alter table price_list_items add constraint price_list_items_vat_code_check check (vat_code ~ '{$name}')");
        DB::statement("alter table price_list_items add constraint price_list_items_state_check check (state in ('confirmed', 'unconfirmed'))");
        DB::statement("alter table price_list_items add constraint price_list_items_origin_check check (origin in ('dictation', 'manual'))");
        DB::statement('alter table price_list_items add constraint price_list_items_version_check check (version >= 1)');
        CompanyTable::enableRls('price_list_items');
    }

    public function down(): void
    {
        Schema::dropIfExists('price_list_items');
    }
};
