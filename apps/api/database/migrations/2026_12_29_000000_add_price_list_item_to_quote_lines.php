<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Položka nabídky ví, ze které položky ceníku je (#1295, rozhodnutí orchestrátora 21. 11. 2026 „1A“):
 * počet použití položky ceníku v odeslaných nabídkách se pak počítá dotazem, sloupec `use_count`
 * nevzniká. Odkaz je jen u původu `price_list` a jen na položku téže firmy (složený klíč). Položka
 * ceníku se nemaže, takže `restrict` odeslanou nabídku nikdy neosiří.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote_lines', function (Blueprint $table) {
            $table->uuid('price_list_item_id')->nullable();
            $table->index(['company_id', 'price_list_item_id']);
            $table->foreign(['company_id', 'price_list_item_id'])->references(['company_id', 'id'])->on('price_list_items')->restrictOnDelete();
        });
        DB::statement("alter table quote_lines add constraint quote_lines_price_list_item_check check (price_list_item_id is null or origin = 'price_list')");
    }

    public function down(): void
    {
        DB::statement('alter table quote_lines drop constraint quote_lines_price_list_item_check');
        Schema::table('quote_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'price_list_item_id']);
            $table->dropIndex(['company_id', 'price_list_item_id']);
            $table->dropColumn('price_list_item_id');
        });
    }
};
