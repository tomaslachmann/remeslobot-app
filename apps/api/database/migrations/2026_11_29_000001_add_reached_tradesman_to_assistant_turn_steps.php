<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Co se voláním nástroje doopravdy stalo u řemeslníka (#745): `reached_tradesman` u výsledku nástroje je
 * jméno události z kódu (žádné osobní údaje ani slova zákazníka); kontrola odpovědi se o ni opírá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->string('reached_tradesman', 64)->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_reached_tradesman_check CHECK (reached_tradesman IS NULL OR (kind = 'tool_result' AND reached_tradesman ~ '".Named::PATTERN."'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('reached_tradesman');
        });
    }
};
