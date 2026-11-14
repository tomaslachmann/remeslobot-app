<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Krátké jméno, iniciála a pády jména člena firmy (#1060, zakladatel 14. 11. 2026: „Navrhne model,
 * opraví v Nastavení“). Stejné sloupce a pravidla jako u člověka (`persons`, #458): dodává je model
 * nebo oprava v Nastavení, kód je neodvozuje (ADR 0041). Čte je aplikace jako jméno, proto vlastní
 * `grant` (práva k `users` jsou po sloupcích).
 */
return new class extends Migration
{
    private const array COLUMNS = ['short_name', 'initial', 'name_forms'];

    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::table('users', function (Blueprint $table) {
            $table->string('short_name')->nullable();
            $table->string('initial', 16)->nullable();
            $table->jsonb('name_forms')->nullable();
        });
        // Přijdou vždy spolu: půlka tvarů by texty složila napůl z dat a napůl z ničeho.
        DB::statement('alter table users add constraint users_name_forms_together_check check ((short_name is null) = (initial is null) and (short_name is null) = (name_forms is null))');
        DB::statement('alter table users add constraint users_name_forms_need_name_check check (short_name is null or name is not null)');
        DB::statement('grant select ('.implode(', ', self::COLUMNS).') on public.users to '.DB::getQueryGrammar()->wrap(Roles::APP));
    }

    public function down(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        DB::statement('revoke select ('.implode(', ', self::COLUMNS).') on public.users from '.DB::getQueryGrammar()->wrap(Roles::APP));
        DB::statement('alter table users drop constraint users_name_forms_need_name_check');
        DB::statement('alter table users drop constraint users_name_forms_together_check');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
