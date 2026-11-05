<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zahozená položka okna diktátu jako krok tahu (#268): převod výstupu i stabilizátor zahodí
 * položku s důvodem a tah ji zapíše, aby ji eval měřil (rozhodnutí manažera k PR #454). Krok nese
 * jen klíč slotu a důvod (strukturované identifikátory, ne text diktátu, ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            // Klíč slotu (`who`, `rows[r1].quantity`…), ke kterému položka patřila.
            $table->string('slot', 128)->nullable();
            $table->string('discard_reason', 64)->nullable();
        });
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_kind_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_kind_check CHECK (kind IN ('model_reply', 'model_failure', 'gate_decision', 'tool_call', 'tool_result', 'proposal', 'event', 'discard'))");
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_discard_check CHECK ((kind = 'discard') = (discard_reason IS NOT NULL AND slot IS NOT NULL) AND (discard_reason IS NULL OR discard_reason ~ '".Named::PATTERN."'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_discard_check');
        DB::statement("DELETE FROM assistant_turn_steps WHERE kind = 'discard'");
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_kind_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_kind_check CHECK (kind IN ('model_reply', 'model_failure', 'gate_decision', 'tool_call', 'tool_result', 'proposal', 'event'))");
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn(['slot', 'discard_reason']);
        });
    }
};
