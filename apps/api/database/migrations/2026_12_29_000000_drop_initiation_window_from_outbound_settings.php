<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Okno zahajovaných zpráv je dohoda firmy `initiation_window` (#260 část a2, ADR 0044; orchestrátor 21. 11. 2026,
 * varianta A: dohoda je jediná pravda). Sloupec nastavení odchozích zpráv proto zaniká; data ani backfill nejsou
 * (před pilotem nejsou firmy). V nastavení zůstávají privilegia (`weekend_reminders`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbound_settings', function (Blueprint $table) {
            $table->dropColumn('initiation_window');
        });
    }

    /** Sloupec jako před migrací: `jsonb` bez výchozí hodnoty; řádky, které mezitím vznikly, dostanou výchozí okno Po–Pá 8–18. */
    public function down(): void
    {
        $daytime = [['08:00', '18:00']];
        Schema::table('outbound_settings', function (Blueprint $table) use ($daytime) {
            $table->jsonb('initiation_window')->default(json_encode(array_fill_keys(['1', '2', '3', '4', '5'], $daytime), JSON_THROW_ON_ERROR));
        });
        DB::statement('alter table outbound_settings alter column initiation_window drop default');
    }
};
