<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Otisky vstupu a výsledku volání nástroje (#1275): podle nich brána pozná, že model potřetí volá totéž se stejným
 * výsledkem. Krok nese jen SHA-256, žádnou kopii vstupu ani výsledku (ADR 0040). `result_hash` má jen krok
 * `tool_result` volání, které se doopravdy provedlo; odmítnuté volání ho nemá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->string('input_hash', 64)->nullable();
            $table->string('result_hash', 64)->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_fingerprints_check CHECK ((input_hash IS NULL OR kind IN ('gate_decision', 'tool_call', 'tool_result')) AND (result_hash IS NULL OR (kind = 'tool_result' AND input_hash IS NOT NULL)) AND (input_hash IS NULL OR input_hash ~ '^[0-9a-f]{64}$') AND (result_hash IS NULL OR result_hash ~ '^[0-9a-f]{64}$'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn(['input_hash', 'result_hash']);
        });
    }
};
