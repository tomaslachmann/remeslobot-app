<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Záznam o výmazu smí mít člověk víckrát (#1569): druhý řádek přidá dočištění toho, co po výmazu dopsaly tahy, které při
 * něm běžely. Počet řádků firmy tak zneplatní shrnutí a větu, které se zrovna skládají z pozdní odpovědi, stejně jako
 * výmaz sám. Tabulka zůstává jen pro připisování, proto druhý řádek a ne počitadlo v tom prvním.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erasure_ledger', function (Blueprint $table): void {
            $table->dropPrimary();
            $table->index(['company_id', 'person_id']);
        });
    }

    public function down(): void
    {
        // Zůstane nejstarší řádek, tedy výmaz sám. RLS platí i pro vlastníka, proto se na mazání vypne.
        DB::statement('alter table erasure_ledger no force row level security');
        DB::statement('delete from erasure_ledger later using erasure_ledger earlier
            where later.company_id = earlier.company_id and later.person_id = earlier.person_id
                and (later.erased_at, later.ctid) > (earlier.erased_at, earlier.ctid)');
        DB::statement('alter table erasure_ledger force row level security');
        Schema::table('erasure_ledger', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'person_id']);
            $table->primary(['company_id', 'person_id']);
        });
    }
};
