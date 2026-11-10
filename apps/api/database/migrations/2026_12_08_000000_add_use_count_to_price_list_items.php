<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Počet použití položky ceníku (`use_count` z datového modelu §7, #294): kolikrát z položky vznikl
 * řádek nabídky nebo dokladu. Existující položky nemají žádné použití, proto výchozí nula.
 * Zvyšuje ho až nabídka, která z ceníku řádky bere (TODO(#273)); do té doby je nula.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_list_items', function (Blueprint $table) {
            $table->unsignedInteger('use_count')->default(0);
        });
        DB::statement('alter table price_list_items add constraint price_list_items_use_count_check check (use_count >= 0)');
    }

    public function down(): void
    {
        Schema::table('price_list_items', function (Blueprint $table) {
            $table->dropColumn('use_count');
        });
    }
};
