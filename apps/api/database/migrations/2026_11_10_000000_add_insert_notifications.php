<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Probuzení workerů po commitu zápisu (#357, ADR 0035: fronta a outbox v PostgreSQL, Redis ne).
 * Zápis do logu událostí a do fronty úloh pošle `NOTIFY`, který databáze doručí až po commitu
 * (po rollbacku vůbec) a stejná upozornění jedné transakce sloučí. Kanál je jméno tabulky,
 * u fronty ještě `:` a jméno fronty, takže worker fronty `assistant` nebudí job pro `default`.
 * Kdo na kanálu čeká, viz `App\Support\Database\Wakeup`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function notify_insert() returns trigger language plpgsql as $$
            begin
                -- Bez argumentu kanál = tabulka; s argumentem ještě hodnota toho sloupce řádku.
                perform pg_notify(case when tg_nargs = 0 then tg_table_name
                    else tg_table_name || ':' || (to_jsonb(new) ->> tg_argv[0]) end, '');
                return null;
            end
            $$;

            create trigger domain_events_notify after insert on domain_events
                for each statement execute function notify_insert();

            create trigger queue_jobs_notify after insert on queue_jobs
                for each row execute function notify_insert('queue');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger queue_jobs_notify on queue_jobs;
            drop trigger domain_events_notify on domain_events;
            drop function notify_insert();
            SQL);
    }
};
