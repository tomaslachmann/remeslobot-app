<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Krátké jméno, iniciála a tvary jména člověka (#458). Dodává je model jako data (ADR 0041), kód je
 * neodvozuje. Bez nich (zatím je nikdo nedodal, model selhal, stávající lidé) se člověk ukazuje
 * svým jménem. Jsou to osobní údaje stejně jako `display_name` (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('persons', function (Blueprint $table) {
            $table->string('short_name')->nullable();
            $table->string('initial', 16)->nullable();
            $table->jsonb('name_forms')->nullable();
        });
        // Přijdou vždy spolu: půlka tvarů by texty složila napůl z dat a napůl z ničeho.
        DB::statement('alter table persons add constraint persons_name_forms_together_check check ((short_name is null) = (initial is null) and (short_name is null) = (name_forms is null))');
        // Tvary bez jména nedávají smysl a po výmazu člověka (#296) je nesmí vrátit ani pozdní odpověď modelu.
        DB::statement('alter table persons add constraint persons_name_forms_need_name_check check (short_name is null or display_name is not null)');
    }

    public function down(): void
    {
        DB::statement('alter table persons drop constraint persons_name_forms_need_name_check');
        DB::statement('alter table persons drop constraint persons_name_forms_together_check');
        Schema::table('persons', function (Blueprint $table) {
            $table->dropColumn(['short_name', 'initial', 'name_forms']);
        });
    }
};
