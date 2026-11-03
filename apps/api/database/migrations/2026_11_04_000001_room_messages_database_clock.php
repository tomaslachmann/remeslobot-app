<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Čas zprávy místnosti z hodin databáze (N10 review #157): `room_messages.created_at` určuje
 * pořadí místnosti a kurzor tahu (`after_input_id`). Hodiny PHP se mezi servery můžou rozejít,
 * takže zpráva commitnutá později by dostala dřívější čas a kurzor by ji přeskočil. Trigger
 * vezme `clock_timestamp()` v okamžiku zápisu, uvnitř zámku místnosti (`TransactionLock`);
 * hodnotu z aplikace přepíše.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function room_messages_database_clock() returns trigger language plpgsql as $$
            begin
                new.created_at := clock_timestamp();
                return new;
            end
            $$;

            create trigger room_messages_database_clock before insert on room_messages
                for each row execute function room_messages_database_clock();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger room_messages_database_clock on room_messages;
            drop function room_messages_database_clock();
            SQL);
    }
};
