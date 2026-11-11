<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paměť o penězích (#975, zakladatel 10. 11. 2026: „Peníze v paměti jen majiteli (Recommended)“):
 * příznak, který při zápisu dává model; kód podle něj jen hlídá, kdo paměť slyší. Paměť zapsaná
 * dřív příznak nemá a chová se jako dosud.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memories', function (Blueprint $table) {
            $table->boolean('about_money')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('memories', function (Blueprint $table) {
            $table->dropColumn('about_money');
        });
    }
};
