<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rod člověka (#2537): v jakém rodě se o něm mluví („jí“, „mu“). Dodá ho model spolu s tvary jména (ADR 0041), kód ho
 * neodvozuje; `null` je neznámý rod (firma, nejasné jméno, záznam z doby před touhle migrací) a nic se podle něj
 * netvrdí. Stávající lidé se hromadně nedoplňují. Je to osobní údaj: CHECK ho bez jména nedovolí, takže ho výmaz (#296)
 * musí vyprázdnit spolu se jménem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->string('gender', 16)->nullable());
        DB::statement("alter table persons add constraint persons_gender_check check (gender is null or (gender in ('female', 'male') and display_name is not null and kind = 'individual'))");
    }

    public function down(): void
    {
        DB::statement('alter table persons drop constraint persons_gender_check');
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('gender'));
    }
};
