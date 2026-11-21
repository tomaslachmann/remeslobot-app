<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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

    public function down(): void
    {
        Schema::table('outbound_settings', function (Blueprint $table) {
            $table->jsonb('initiation_window')->default('{}');
        });
    }
};
