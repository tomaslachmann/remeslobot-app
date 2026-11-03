<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('model_calls', function (Blueprint $table) {
            $table->string('usage_state', 16)->default('unknown');
        });
        // Historická odpověď obsahuje i usage, včetně odpovědi odmítnuté validací.
        DB::table('model_calls')->whereNotNull('response')->update(['usage_state' => 'complete']);
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_kind_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_kind_check CHECK (kind IN ('model_reply', 'model_failure', 'gate_decision', 'tool_call', 'tool_result', 'proposal', 'event'))");
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_reply_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_reply_check CHECK ((kind IN ('model_reply', 'model_failure')) = (model_call_id IS NOT NULL) AND (kind IN ('gate_decision', 'tool_call', 'tool_result')) = (reply_seq IS NOT NULL AND tool_index IS NOT NULL))");
        DB::statement("ALTER TABLE model_calls ADD CONSTRAINT model_calls_usage_state_check CHECK (usage_state IN ('unknown', 'partial', 'complete'))");
    }

    public function down(): void
    {
        // Staré schéma tyto kroky neumí; samotná útrata zůstává v model_calls i souhrnu tahu.
        DB::table('assistant_turn_steps')->where('kind', 'model_failure')->delete();
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_reply_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_reply_check CHECK ((kind = 'model_reply') = (model_call_id IS NOT NULL) AND (kind IN ('gate_decision', 'tool_call', 'tool_result')) = (reply_seq IS NOT NULL AND tool_index IS NOT NULL))");
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_kind_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_kind_check CHECK (kind IN ('model_reply', 'gate_decision', 'tool_call', 'tool_result', 'proposal', 'event'))");
        DB::statement('ALTER TABLE model_calls DROP CONSTRAINT model_calls_usage_state_check');
        Schema::table('model_calls', function (Blueprint $table) {
            $table->dropColumn('usage_state');
        });
    }
};
