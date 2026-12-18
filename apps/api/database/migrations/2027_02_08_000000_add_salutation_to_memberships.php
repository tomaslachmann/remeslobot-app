<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jak parťák oslovuje člena v rozhovoru s ním (#1651): přesně tak, jak to člen řekl („Pepo“); vokativ si tvoří model,
 * kód nic neskloňuje (ADR 0041). Patří členovi, ne firmě. Dokud je prázdné, parťák člena oslovuje jménem účtu jako dosud.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('salutation', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('salutation'));
    }
};
