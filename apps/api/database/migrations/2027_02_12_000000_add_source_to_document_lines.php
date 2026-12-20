<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zdroj položky dokladu (#1464, CONTEXT: Náklad, Účtenka, Koncept): přeúčtovaná položka odkazuje na náklad
 * (`source_cost_id`) a případně na položku jeho účtenky (`source_receipt_line_id`). Zdroj je oddělený od původu ceny
 * (`origin`), ten dál říká `price_list` nebo `said`. Oba sloupce jsou nullable: běžná položka zdroj nemá.
 *
 * Náklad je v téže firmě (složený cizí klíč). Položka účtenky patří k témuž nákladu: cizí klíč přes firmu, náklad
 * a položku (`MATCH SIMPLE`, takže bez položky účtenky se nekontroluje), proto unikát na `cost_receipt_lines`.
 * Položka účtenky bez nákladu být nemůže. Že náklad patří zakázce konceptu, není zrušený a není jinde, hlídá úprava
 * konceptu (`DraftLineSources`); položky vystaveného dokladu se dál nemění (`document_line_immutable`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cost_receipt_lines', function (Blueprint $table) {
            $table->unique(['company_id', 'cost_id', 'id']);
        });
        Schema::table('document_lines', function (Blueprint $table) {
            CompanyTable::foreign($table, 'source_cost_id', 'costs')->nullable();
            $table->uuid('source_receipt_line_id')->nullable();
            $table->foreign(['company_id', 'source_cost_id', 'source_receipt_line_id'])
                ->references(['company_id', 'cost_id', 'id'])->on('cost_receipt_lines')->restrictOnDelete();
        });
        DB::statement('alter table document_lines add constraint document_lines_source_check check (source_receipt_line_id is null or source_cost_id is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table document_lines drop constraint document_lines_source_check');
        Schema::table('document_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'source_cost_id', 'source_receipt_line_id']);
            $table->dropForeign(['company_id', 'source_cost_id']);
            $table->dropIndex(['company_id', 'source_cost_id']);
            $table->dropColumn(['source_cost_id', 'source_receipt_line_id']);
        });
        Schema::table('cost_receipt_lines', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'cost_id', 'id']);
        });
    }
};
