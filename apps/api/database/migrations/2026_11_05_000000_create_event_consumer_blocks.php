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
        DB::statement('create unique index domain_events_company_seq_unique on domain_events (company_id, seq)');
        DB::statement('create index domain_events_company_consumer_order on domain_events (company_id, tx_id, seq)');
        Schema::create('event_consumer_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('consumer', 64);
            $table->foreign('consumer')->references('name')->on('event_consumers')->restrictOnDelete();
            $table->bigInteger('last_seq');
            $table->bigInteger('failed_seq');
            $table->foreign(['company_id', 'failed_seq'])->references(['company_id', 'seq'])->on('domain_events')->restrictOnDelete();
            $table->integer('failures');
            $table->timestampTz('retry_at');
            $table->timestampsTz();
            $table->unique(['company_id', 'consumer']);
            $table->index(['consumer', 'retry_at']);
        });
        DB::statement("alter table event_consumer_blocks add column last_tx_id xid8 not null default '0'");
        DB::statement('alter table event_consumer_blocks add constraint event_consumer_blocks_failures_check check (failures >= 0)');
        CompanyTable::enableRls('event_consumer_blocks');

        // Provozní přehled a nalezení splatných firem: jen ID a technický stav, nikdy payload.
        Roles::assertMigratable(DB::connection(), 'event_consumer_blocks', [Roles::APP]);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_positions(wanted_consumer text, due_only boolean, max_rows integer, skip_rows integer)
            returns table (id uuid, company_id uuid, consumer text, failed_seq bigint, failures integer, retry_at timestamptz, event_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select b.id, b.company_id, b.consumer, b.failed_seq, b.failures, b.retry_at, e.id
                from public.event_consumer_blocks b
                left join public.domain_events e on e.company_id = b.company_id and e.seq = b.failed_seq
                where (wanted_consumer is null or b.consumer = wanted_consumer)
                  and (not due_only or b.retry_at <= now())
                order by b.retry_at, b.id limit least(greatest(max_rows, 1), 500) offset greatest(skip_rows, 0)
            $$
            SQL);
        DB::statement('revoke all on function event_consumer_block_positions(text, boolean, integer, integer) from public');
        DB::statement('grant execute on function event_consumer_block_positions(text, boolean, integer, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists event_consumer_block_positions(text, boolean, integer, integer)');
        Schema::dropIfExists('event_consumer_blocks');
        DB::statement('drop index if exists domain_events_company_consumer_order');
        DB::statement('drop index if exists domain_events_company_seq_unique');
    }
};
