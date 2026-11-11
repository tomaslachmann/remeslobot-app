<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rod účtu (#992, zakladatel 11. 11. 2026: „Zatím nechat, opravit s rodem účtu (Recommended)“):
 * podle něj aplikace řekne o členovi „řekla“. Ze jména se neodvozuje (ADR 0041); kdo ho nemá,
 * má `null` a mluví se o něm jako dosud. Číst ho smí aplikace jako jméno, proto vlastní `grant`
 * (práva k `users` jsou po sloupcích).
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::table('users', function (Blueprint $table) {
            $table->string('gender', 16)->nullable();
        });
        DB::statement("alter table users add constraint users_gender_check check (gender in ('female', 'male'))");
        DB::statement('grant select (gender) on public.users to '.DB::getQueryGrammar()->wrap(Roles::APP));
    }

    public function down(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        DB::statement('revoke select (gender) on public.users from '.DB::getQueryGrammar()->wrap(Roles::APP));
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('gender');
        });
    }
};
