<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Zpráva, kterou člen firmy napsal sám, nese jeho účet (#1211): výloha ji podepíše jeho jménem.
 * Parťák ani zákazník ho nemají. Starší řádky zůstávají bez něj (žádná data před pilotem).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages add column author_user_id uuid');
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop column author_user_id');
    }
};
