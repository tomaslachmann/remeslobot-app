<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Druh neúspěchu u výsledku nástroje, který si pokusy hlídá sám (#1716, `AttemptFailure`): nález kontroly tvrzení
 * a formální neúspěch mají každý vlastní strop. Jen u chybového výsledku; bez druhu (i kroky před touto migrací)
 * se chyba počítá jako nález, jako dřív, proto žádné doplňování starých řádků.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->string('failure', 16)->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_failure_check CHECK (failure IS NULL OR (kind = 'tool_result' AND is_error AND failure IN ('finding', 'formal')))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('failure');
        });
    }
};
