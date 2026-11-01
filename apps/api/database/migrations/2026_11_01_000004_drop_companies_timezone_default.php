<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Výchozí pásmo firmy je jen v modelu (`Company::$attributes`), aby ho měl i čerstvě
 * založený model, ne až znovu načtený. Databáze bez výchozí hodnoty pak odmítne
 * firmu, která pásmo nemá, místo aby ho tiše doplnila.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table companies alter column timezone drop default');
    }

    public function down(): void
    {
        DB::statement("alter table companies alter column timezone set default 'Europe/Prague'");
    }
};
