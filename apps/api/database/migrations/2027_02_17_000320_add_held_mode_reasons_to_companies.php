<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Další důvody úsporného režimu vedle ukazovaného `mode_reason` (#320): jméno důvodu → od kdy platí. Režim skončí,
 * až nezbude žádný. Mění je jen přepínač `SwitchReducedMode`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->jsonb('held_mode_reasons')->nullable());
        DB::statement("alter table companies add constraint companies_held_mode_reasons_check check (held_mode_reasons is null or (mode = 'reduced' and jsonb_typeof(held_mode_reasons) = 'object'))");
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('held_mode_reasons'));
    }
};
