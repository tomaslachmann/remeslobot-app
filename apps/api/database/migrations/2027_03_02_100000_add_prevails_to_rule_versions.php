<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Přednost dohody (ADR 0051, #2537; zakladatel 28. 12. 2026: „…při těhle případech se bára zeptá a my budeme mít nějaké
 * “super” pravidlo na tyto případy mixu“). Kde se dvě dohody střetnou a žádná není rozsahem i oblastí uvnitř druhé,
 * Bára se zeptá; dohoda s předností takový střet rozhodne. Verze je neměnná, přednost se proto řekne při zápisu. Před
 * pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rule_versions', function (Blueprint $table): void {
            $table->boolean('prevails')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('rule_versions', function (Blueprint $table): void {
            $table->dropColumn('prevails');
        });
    }
};
