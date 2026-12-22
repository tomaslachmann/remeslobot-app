<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Původ události (#2196, ADR 0049 zásada 10): `direct` = aktér jednal bez stropu verdiktu. U řemeslníka tedy sám, ne příkazem
 * schválené karty (ta běží také za něj, ale pod stropem). Druh aktéra to nepozná. Starší události zůstanou `false`:
 * původ se u nich neví a do rozhovoru se nedoplňují.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_events', function (Blueprint $table) {
            $table->boolean('direct')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('domain_events', function (Blueprint $table) {
            $table->dropColumn('direct');
        });
    }
};
