<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zrušení chybně zapsaného nákladu (#1544): stav, ne smazání. Zrušený náklad má čas zrušení, obnovení ho vynuluje;
 * řádek, údaje i doklad zůstávají (mazání dál hlídá trigger `require_action_for_delete`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->timestampTz('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('costs', function (Blueprint $table) {
            $table->dropColumn('cancelled_at');
        });
    }
};
