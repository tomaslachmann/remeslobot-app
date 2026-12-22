<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table price_list_items drop constraint price_list_items_origin_check');
        DB::statement("alter table price_list_items add constraint price_list_items_origin_check check (origin in ('dictation','conversation','manual','photo'))");

        // Stejný obsah může přijít jako jiný soubor. Podklad drží i neúplné řádky bez vymyšlené ceny nebo jednotky.
        Schema::create('price_list_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->string('sha256', 64);
            $table->unique(['company_id', 'sha256']);
            $table->string('run_key');
            $table->jsonb('lines');
            $table->timestampTz('created_at');
        });
        CompanyTable::enableRls('price_list_photos');
    }

    public function down(): void
    {
        // S existujícími položkami z fotek rollback odmítne CHECK, původ se neztratí.
        DB::statement('alter table price_list_items drop constraint price_list_items_origin_check');
        DB::statement("alter table price_list_items add constraint price_list_items_origin_check check (origin in ('dictation','conversation','manual'))");
        Schema::dropIfExists('price_list_photos');
    }
};
