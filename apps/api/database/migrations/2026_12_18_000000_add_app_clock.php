<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jedny hodiny pro zprávy místnosti, odchozí zprávy a rozhodnutí o návrzích (#756 A5): `app_clock()`
 * je okamžik na hodinách databáze (`clock_timestamp()`). Z nich bere trigger čas zprávy místnosti
 * (`created_at`, pořadí místnosti) a z nich čte i aplikace (`RoomTimeline::clock()`): okno na vrácení,
 * den firmy, okamžik souhlasu i stáří odesílání tak leží na stejné ose, i když má každý server
 * aplikace jiné hodiny (N10 review #157, migrace `2026_11_04_000001_room_messages_database_clock`).
 *
 * Nastavení spojení `app.clock` hodiny zastaví v daném okamžiku. Je jen pro simulovaný čas (testy, běh
 * evalů) přes `App\Support\Time\DatabaseClock`, který v provozu odmítne; kdo ho smí volat, hlídá arch
 * test `ModuleBoundariesTest`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function app_clock() returns timestamptz language sql volatile as $$
                select coalesce(nullif(current_setting('app.clock', true), '')::timestamptz, clock_timestamp())
            $$;

            create or replace function room_messages_database_clock() returns trigger language plpgsql as $$
            begin
                new.created_at := public.app_clock();
                return new;
            end
            $$;
            SQL);
        DB::statement('revoke all on function app_clock() from public');
        DB::statement('grant execute on function app_clock() to '.Roles::APP);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function room_messages_database_clock() returns trigger language plpgsql as $$
            begin
                new.created_at := clock_timestamp();
                return new;
            end
            $$;

            drop function app_clock();
            SQL);
    }
};
