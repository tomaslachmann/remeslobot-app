<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Co se Báře vybavilo u výsledku nástroje (#902): `recalled` nese jen odkazy, tedy adresy
 * záznamů, na které přišla řeč (`about`), ID vybavených pamětí (`memories`) a počet těch, které
 * se nevešly (`omitted`). Text paměti v kroku není (ADR 0040): obnovený tah ho podle ID přečte
 * znovu, takže po „tohle zapomeň“ v kroku nic nezůstane.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->jsonb('recalled')->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_recalled_check CHECK (recalled IS NULL OR (kind = 'tool_result' AND jsonb_typeof(recalled) = 'object'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('recalled');
        });
    }
};
