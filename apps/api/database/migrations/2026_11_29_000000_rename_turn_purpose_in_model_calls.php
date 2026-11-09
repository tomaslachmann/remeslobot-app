<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Účel volání v tahu je anglický klíč (#758). Mění se jen sloupec: `request` je záznam toho, co
 * se poslalo, a uloženou hodnotu při obnově tahu přeloží kodek. Check `model_calls_company_or_eval`
 * se to netýká, řádky bez firmy jsou jen `eval`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('model_calls')->where('purpose', 'tah')->update(['purpose' => 'turn']);
    }

    public function down(): void
    {
        DB::table('model_calls')->where('purpose', 'turn')->update(['purpose' => 'tah']);
    }
};
