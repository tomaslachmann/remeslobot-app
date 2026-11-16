<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tah z podnětů (`trigger = event`, myslící tah, #1093) nebere vstupy ze zpráv subjektu: jeho vstupy
 * jsou podněty s jeho `turn_id`. Do `last_input_id`, kurzoru zpráv, id podnětu nepatří (rozhodnutí
 * orchestrátora 15. 11. 2026), proto je u něj prázdné. Tah s jiným podnětem ho mít musí dál.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table assistant_turns alter column last_input_id drop not null');
        DB::statement("alter table assistant_turns add constraint assistant_turns_last_input_check check ((trigger = 'event') = (last_input_id is null))");
    }

    public function down(): void
    {
        DB::statement('alter table assistant_turns drop constraint assistant_turns_last_input_check');
        DB::statement('alter table assistant_turns alter column last_input_id set not null');
    }
};
