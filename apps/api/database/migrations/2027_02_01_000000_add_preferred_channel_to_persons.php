<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Přání kanálu (#1996, zakladatel 13. 12. 2026: „Zapíše rovnou“): jméno kanálu z registru, kterým chce člověk dostávat
 * všechno, co mu zahajujeme. `null` = žádné přání, platí výchozí pravidlo kanálu. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table): void {
            $table->string('preferred_channel', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('persons', function (Blueprint $table): void {
            $table->dropColumn('preferred_channel');
        });
    }
};
