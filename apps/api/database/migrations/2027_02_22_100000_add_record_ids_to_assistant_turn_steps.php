<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Čeho se volání nástroje týkalo (#1569): `record_ids` je seznam ID záznamů ze vstupu volání, z jeho výsledku
 * pro model, z bloku do rozhovoru a z toho, čeho se výsledek týká (dotčené záznamy, čekající karta, agregáty zapsané jeho akcí). Jen ID, žádný text (ADR 0040), takže zůstává s kostrou kroku
 * i po retenci `model_calls` a paměti nástrojů. Podle něj výmaz člověka pozná tahy rozhovoru řemeslníka, ve kterých Bára
 * s vymazaným pracovala. Starší kroky ho nemají a nedoplňují se.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->jsonb('record_ids')->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_record_ids_check CHECK (record_ids IS NULL OR (kind = 'tool_result' AND jsonb_typeof(record_ids) = 'array'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('record_ids');
        });
    }
};
