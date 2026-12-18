<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zápisník (CONTEXT: Zápisník, #299): záznamy řemeslníka v seznamech, které si pojmenuje on nebo Bára („Nákup“,
 * „Půjčovna“…); seznam je jen jméno u záznamu, žádné pevné druhy (zakladatel 18. 12. 2026). Záznam má stav
 * otevřeno, hotovo, nebo zrušeno: zrušení je stav, ne smazání. Volitelně množství s jednotkou z výčtu `Unit`,
 * zakázku téže firmy (složený cizí klíč) a původ (z rozhovoru, nebo z nabídky). `version` posouvá každá akce,
 * která řádek mění (ADR 0038). Zapisuje se jen akcemi v `Actions::run` (RLS).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notebook_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs')->nullable();
            $table->string('list', 60);
            $table->string('text', 300);
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('unit', 32)->nullable();
            $table->string('origin', 16);
            $table->string('state', 16)->default('open');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->index(['company_id', 'list', 'state']);
        });
        DB::statement(<<<'SQL'
            alter table notebook_entries
                add constraint notebook_entries_state_check check (state in ('open', 'done', 'cancelled')),
                add constraint notebook_entries_unit_check check (unit is null or unit in ('metre', 'square_metre', 'cubic_metre', 'piece', 'package', 'hour', 'day', 'kilogram', 'tonne', 'litre', 'lump_sum', 'kilometre', 'set', 'roll')),
                add constraint notebook_entries_origin_check check (origin in ('conversation', 'quote')),
                add constraint notebook_entries_text_check check (length(btrim(list)) > 0 and length(btrim(text)) > 0),
                add constraint notebook_entries_quantity_check check (quantity > 0 and (unit is null or quantity is not null))
            SQL);
        CompanyTable::enableRls('notebook_entries');
    }

    public function down(): void
    {
        Schema::dropIfExists('notebook_entries');
    }
};
