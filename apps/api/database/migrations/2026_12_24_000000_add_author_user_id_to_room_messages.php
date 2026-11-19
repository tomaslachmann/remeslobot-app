<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Zpráva, kterou člen firmy napsal sám, nese jeho účet (#1211): výloha ji podepíše jeho jménem.
 * Parťák ani zákazník ho nemají. Na rozdíl od `approved_by` (holé uuid) má cizí klíč na `users`: smazaný účet
 * zprávu nechá a výloha ji podepíše zástupným slovem. Starší řádky zůstávají bez něj (žádná data před pilotem).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table room_messages add column author_user_id uuid references users (id) on delete set null');
    }

    public function down(): void
    {
        DB::statement('alter table room_messages drop column author_user_id');
    }
};
