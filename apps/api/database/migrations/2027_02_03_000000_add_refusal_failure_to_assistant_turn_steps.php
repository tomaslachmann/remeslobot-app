<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Druh neúspěchu `refusal` (`AttemptFailure::Refusal`, #2051): odmítnutí cesty nástroje před kontrolou, které se do pokusů
 * nepočítá. Jen rozšíří povolené hodnoty; staré řádky se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_failure_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_failure_check CHECK (failure IS NULL OR (kind = 'tool_result' AND is_error AND failure IN ('finding', 'formal', 'refusal')))");
    }

    public function down(): void
    {
        // Bez druhu je chyba nález, tedy stav před #2051; jinak by starý CHECK řádky s `refusal` odmítl.
        DB::statement("UPDATE assistant_turn_steps SET failure = NULL WHERE failure = 'refusal'");
        DB::statement('ALTER TABLE assistant_turn_steps DROP CONSTRAINT assistant_turn_steps_failure_check');
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_failure_check CHECK (failure IS NULL OR (kind = 'tool_result' AND is_error AND failure IN ('finding', 'formal')))");
    }
};
