<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Druh exportu (#301): všechna data firmy (`company_data`, dosavadní řádky), nebo balík pro účetní za měsíc. Měsíc je
 * jeho první den; mají ho jen druhy, které jsou za období. Připravovaný je nejvýš jeden export téhož druhu a měsíce,
 * takže balík nečeká na export všech dat ani naopak.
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
    }

    public function down(): void
    {
        DB::statement('drop index company_exports_one_preparing');
        DB::statement("delete from company_exports where kind <> 'company_data'");
        DB::statement("create unique index company_exports_one_preparing on company_exports (company_id) where state = 'preparing'");
        Schema::table('company_exports', function (Blueprint $table) {
            $table->dropColumn(['kind', 'month']);
        });
    }
};
