<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Pořadí zápisu napříč firmami; commituje se mimo pořadí (čtení konzumentů viz níž).
            $table->bigInteger('seq')->generatedAs()->always()->unique();
            $table->string('type', 64);
            $table->smallInteger('schema_version');
            $table->string('aggregate_type', 64);
            $table->uuid('aggregate_id');
            $table->string('actor_kind', 32);
            $table->uuid('actor_id')->nullable();
            // Příkaz v `action_invocations`, který událost zapsal (ADR 0038).
            CompanyTable::foreign($table, 'causation_id', 'action_invocations');
            // Bez osobních údajů (ADR 0040), tvar hlídá registr typů.
            $table->jsonb('payload');
            // Doplní trigger níž.
            $table->timestampTz('occurred_at');
            $table->date('local_date');
            $table->index(['company_id', 'seq']);
            $table->index(['company_id', 'local_date']);
        });
        // Transakce zápisu: konzumenti čtou v pořadí (tx_id, seq) jen pod `pg_snapshot_xmin`,
        // aby nepřeskočili událost transakce, která commitne později (ADR 0038).
        DB::statement('alter table domain_events add column tx_id xid8 not null');
        DB::statement('create index domain_events_consumer_order on domain_events (tx_id, seq)');
        DB::statement("alter table domain_events add constraint domain_events_payload_object check (jsonb_typeof(payload) = 'object')");

        // Transakci, čas i den firmy určuje databáze, hodnoty z aplikace se přepíšou.
        DB::statement(<<<'SQL'
            create or replace function domain_events_stamp() returns trigger language plpgsql as $$
            declare
                tz text := (select timezone from companies where id = new.company_id);
            begin
                if tz is null then
                    raise exception 'Událost firmy %, kterou transakce nevidí.', new.company_id using errcode = '23503';
                end if;
                new.tx_id := pg_current_xact_id();
                new.occurred_at := now();
                new.local_date := (new.occurred_at at time zone tz)::date;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger domain_events_stamp before insert on domain_events for each row execute function domain_events_stamp()');

        // Firemní tabulka jen pro připisování: čtení podle firmy, zápis jen v akci, měnit ani mazat nic.
        CompanyTable::appendOnly('domain_events');

        Schema::create('event_consumers', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->bigInteger('last_seq')->default(0);
            // Selhání na události `failed_seq`: kolikrát po sobě a kdy to zkusit znovu (odklad).
            $table->bigInteger('failed_seq')->nullable();
            $table->integer('failures')->default(0);
            $table->timestampTz('retry_at')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
        });
        DB::statement("alter table event_consumers add column last_tx_id xid8 not null default '0'");

        // Místa nových událostí napříč firmami pro worker konzumentů: jen pořadí a firma, obsah
        // se čte v kontextu firmy pod RLS. Běží s právy vlastníka (obchází RLS), proto je úzká
        // a spustit ji smí jen aplikace (role ověřila `CompanyTable::appendOnly` výš). Kurzor
        // s transakcí, která v tomhle clusteru ještě nebyla (logická obnova do jiného clusteru,
        // README), by tiše přeskočil všechno až do ní: funkce proto selže.
        DB::statement(<<<'SQL'
            create or replace function domain_event_positions(after_tx xid8, after_seq bigint, max_rows integer)
            returns table (tx_id xid8, seq bigint, company_id uuid)
            language plpgsql stable security definer set search_path = pg_catalog, pg_temp
            as $$
            declare
                snapshot pg_snapshot := pg_current_snapshot();
            begin
                if after_tx > pg_snapshot_xmax(snapshot) then
                    raise exception 'Kurzor % je z jiného clusteru (cursor from another cluster), viz README: obnova logu událostí.', after_tx
                        using errcode = '22023';
                end if;

                return query
                    select e.tx_id, e.seq, e.company_id
                    from public.domain_events e
                    where (e.tx_id, e.seq) > (after_tx, after_seq)
                      and e.tx_id < pg_snapshot_xmin(snapshot)
                    order by e.tx_id, e.seq
                    limit max_rows;
            end
            $$
            SQL);
        DB::statement('revoke all on function domain_event_positions(xid8, bigint, integer) from public');
        DB::statement('grant execute on function domain_event_positions(xid8, bigint, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists domain_event_positions(xid8, bigint, integer)');
        Schema::dropIfExists('event_consumers');
        Schema::dropIfExists('domain_events');
        DB::statement('drop function if exists domain_events_stamp()');
    }
};
