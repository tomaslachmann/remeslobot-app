<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strop verdiktu s rozsahem u rozhodnutí brány (#344): obnovený tah bere rozhodnutí z kroku
 * a provede nástroj pod týmž stropem, brána znovu nerozhoduje. `ceiling` je nejpřísnější
 * rozhodnutí třídy rizika, které se pod stropem provede, `ceiling_person_id` zákazník rozsahu
 * (jen odkaz bez cizího klíče, jako ostatní odkazy kroku; `null` = volání bez zákazníka)
 * a `ceiling_granted` výslovný příznak, že brána pustila akci podle povolení oblasti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->string('ceiling', 32)->nullable();
            $table->uuid('ceiling_person_id')->nullable();
            $table->boolean('ceiling_granted')->default(false);
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_ceiling_check CHECK ((ceiling IS NULL OR kind = 'gate_decision') AND (ceiling_person_id IS NULL OR ceiling IS NOT NULL) AND (NOT ceiling_granted OR ceiling IS NOT NULL) AND ceiling ~ '^[a-z][a-z0-9_]*$')");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn(['ceiling', 'ceiling_person_id', 'ceiling_granted']);
        });
    }
};
