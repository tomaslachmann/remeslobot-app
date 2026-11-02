<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kontrola virů (#160): každý obsah (`file_objects`) projde kontrolou dřív, než ho kdokoli
 * přečte. Zavirovaný obsah zůstane skrytý natrvalo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('file_objects', function (Blueprint $table) {
            // Existující objekty z doby před kontrolou čekají na kontrolu jako nové.
            $table->string('scan_status')->default('pending');
            $table->string('scan_signature')->nullable();
            $table->timestampTz('scanned_at')->nullable();
        });
        DB::statement("alter table file_objects add constraint file_objects_scan_status_check check (scan_status in ('pending', 'clean', 'infected', 'failed'))");
        DB::statement(<<<'SQL'
            create or replace function keep_infected_file_object() returns trigger language plpgsql as $$
            begin
                if old.scan_status = 'infected' and new.scan_status is distinct from 'infected' then
                    raise exception 'Zavirovaný soubor zůstává skrytý.' using errcode = '23514';
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger keep_infected_file_object before update on file_objects for each row execute function keep_infected_file_object()');
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists keep_infected_file_object on file_objects');
        DB::statement('drop function if exists keep_infected_file_object()');
        DB::statement('alter table file_objects drop constraint if exists file_objects_scan_status_check');
        Schema::table('file_objects', function (Blueprint $table) {
            $table->dropColumn(['scan_status', 'scan_signature', 'scanned_at']);
        });
    }
};
