<?php

use App\Support\Tenancy\Internal\RowPolicies;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Otisky vstupu a výsledku volání nástroje (#1275): podle nich brána pozná, že model potřetí volá totéž se stejným
 * výsledkem. Krok nese jen SHA-256, žádnou kopii vstupu ani výsledku. Otisk nesoleného vstupu s telefonem nebo e-mailem
 * je ale pseudonym osobního údaje (ADR 0040), proto žije jen po dobu tahu: obnova po pádu ho potřebuje, po konci tahu ho
 * deník nuluje, a protože kostra kroků je jinak jen k připisování, dostává aplikace právo měnit právě tyto dva sloupce.
 * `input_hash` má každý krok volání, `result_hash` jen krok `tool_result` volání, které se doopravdy provedlo.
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
        // Jen měnit smí aplikace v kontextu firmy jen tyhle dva sloupce; mazat dál nesmí.
        $tenant = 'company_id = '.RowPolicies::CURRENT_COMPANY;
        DB::statement("CREATE POLICY company_update ON assistant_turn_steps FOR UPDATE USING ({$tenant}) WITH CHECK ({$tenant})");
        DB::statement('GRANT UPDATE (input_hash, result_hash) ON assistant_turn_steps TO "'.Roles::APP.'"');
    }

    public function down(): void
    {
        DB::statement('DROP POLICY company_update ON assistant_turn_steps');
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn(['input_hash', 'result_hash']);
        });
    }
};
