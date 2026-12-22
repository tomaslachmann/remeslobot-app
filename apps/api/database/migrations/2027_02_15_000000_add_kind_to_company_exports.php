<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Druh exportu (#301): všechna data firmy (`company_data`, dosavadní řádky), nebo balík pro účetní za měsíc. Měsíc je
 * jeho první den; mají ho jen druhy, které jsou za období. Připravovaný je nejvýš jeden export téhož druhu a měsíce,
 * takže balík nečeká na export všech dat ani naopak.
 *
 * `company_export_items` je obsah hotového exportu: které záznamy opravdu nese. Vede ho druh exportu, který podle něj
 * pozná, co už předal (doklady a náklady v balíku pro účetní). `missing` je, co ze záznamu v exportu chybí („PDF“). Druh záznamu je jméno, ne cizí klíč, aby tabulka stačila i dalším.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_exports', function (Blueprint $table) {
            $table->string('kind', 32)->default('company_data');
            $table->date('month')->nullable();
        });
        DB::statement("alter table company_exports add constraint company_exports_kind_check check (kind ~ '".Named::PATTERN."'), add constraint company_exports_month_check check (extract(day from month) = 1)");
        DB::statement('drop index company_exports_one_preparing');
        DB::statement("create unique index company_exports_one_preparing on company_exports (company_id, kind, month) nulls not distinct where state = 'preparing'");
        Schema::create('company_export_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'export_id', 'company_exports', index: false);
            $table->string('item_type', 32);
            $table->uuid('item_id');
            $table->jsonb('missing')->default('[]');
            $table->unique(['company_id', 'export_id', 'item_type', 'item_id'], 'company_export_items_once');
            $table->index(['company_id', 'item_type', 'item_id']);
        });
        DB::statement("alter table company_export_items add constraint company_export_items_type_check check (item_type ~ '".Named::PATTERN."')");
        CompanyTable::enableRls('company_export_items');
    }

    public function down(): void
    {
        Schema::dropIfExists('company_export_items');
        DB::statement('drop index company_exports_one_preparing');
        DB::statement("delete from company_exports where kind <> 'company_data'");
        DB::statement("create unique index company_exports_one_preparing on company_exports (company_id) where state = 'preparing'");
        Schema::table('company_exports', function (Blueprint $table) {
            $table->dropColumn(['kind', 'month']);
        });
    }
};
