<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Otázka řemeslníkovi, kterou volání nástroje zajistilo mimo tah (rozhodnutí k PR #401, srážka
 * termínu v tahu zákazníka): otázku srážky založí konzument logu bez tahu, takže ji tah mezi svými
 * návrhy nenajde. `pending_question` u výsledku nástroje je druh obsahu té otázky (jméno modulu
 * obsahu, žádné osobní údaje); podle něj tah pozná, že otázka předání nahradí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->string('pending_question', 64)->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_pending_question_check CHECK (pending_question IS NULL OR (kind = 'tool_result' AND pending_question ~ '".Named::PATTERN."'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('pending_question');
        });
    }
};
