<?php

use App\Support\Retry\Backoff;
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
        DB::statement('drop index domain_events_company_id_seq_index');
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
            $table->timestampTz('retry_at')->nullable();
            $table->string('status', 16)->default('retrying');
            $table->boolean('internal_error')->default(false);
            $table->timestampsTz();
            $table->unique(['company_id', 'consumer']);
            $table->index(['consumer', 'retry_at']);
        });
        DB::statement("alter table event_consumer_blocks add column last_tx_id xid8 not null default '0'");
        DB::statement('alter table event_consumer_blocks add constraint event_consumer_blocks_failures_check check (failures >= 0)');
        DB::statement("alter table event_consumer_blocks add constraint event_consumer_blocks_status_check check (status in ('retrying', 'stopped'))");
        CompanyTable::enableRls('event_consumer_blocks');

        // Provozní přehled a nalezení splatných firem: jen ID a technický stav, nikdy payload.
        Roles::assertMigratable(DB::connection(), 'event_consumer_blocks', [Roles::APP]);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_positions(wanted_consumer text, due_only boolean, max_rows integer, skip_rows integer)
            returns table (id uuid, company_id uuid, consumer text, failed_seq bigint, failures integer, retry_at timestamptz, event_id uuid, status text)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select b.id, b.company_id, b.consumer, b.failed_seq, b.failures, b.retry_at, e.id, b.status::text
                from public.event_consumer_blocks b
                left join public.domain_events e on e.company_id = b.company_id and e.seq = b.failed_seq
                where (wanted_consumer is null or b.consumer = wanted_consumer)
                  and (not due_only or (b.status = 'retrying' and b.retry_at <= now()))
                order by b.retry_at, b.id limit least(greatest(max_rows, 1), 500) offset greatest(skip_rows, 0)
            $$
            SQL);
        DB::statement('revoke all on function event_consumer_block_positions(text, boolean, integer, integer) from public');
        DB::statement('grant execute on function event_consumer_block_positions(text, boolean, integer, integer) to '.Roles::APP);

        // These narrow functions mutate only the current company's technical state. They never
        // record business actions or accept a company ID; the failed event has a composite FK.
        DB::statement('revoke insert, update, delete, truncate on event_consumer_blocks from '.Roles::APP);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_insert(p_id uuid, p_consumer text, p_tx xid8, p_seq bigint, p_failed bigint)
            returns void language sql security definer set search_path = pg_catalog, pg_temp as $$
                insert into public.event_consumer_blocks (id, company_id, consumer, last_tx_id, last_seq, failed_seq, failures, retry_at, created_at, updated_at)
                values (p_id, nullif(current_setting('app.company_id', true), '')::uuid, p_consumer, p_tx, p_seq, p_failed, 1, now() + interval '1 second', now(), now())
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_advance(p_consumer text, p_tx xid8, p_seq bigint, p_failed bigint)
            returns void language sql security definer set search_path = pg_catalog, pg_temp as $$
                update public.event_consumer_blocks set last_tx_id = p_tx, last_seq = p_seq, failed_seq = p_failed,
                    failures = 0, retry_at = now() - interval '1 second', internal_error = false, updated_at = now()
                where company_id = nullif(current_setting('app.company_id', true), '')::uuid and consumer = p_consumer
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_release(p_consumer text)
            returns void language sql security definer set search_path = pg_catalog, pg_temp as $$
                delete from public.event_consumer_blocks
                where company_id = nullif(current_setting('app.company_id', true), '')::uuid and consumer = p_consumer
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function event_consumer_block_retry(p_consumer text)
            returns boolean language sql security definer set search_path = pg_catalog, pg_temp as $$
                with changed as (update public.event_consumer_blocks set failures = 0, status = 'retrying',
                    internal_error = false, retry_at = now() - interval '1 second', updated_at = now()
                    where company_id = nullif(current_setting('app.company_id', true), '')::uuid and consumer = p_consumer returning 1)
                select exists (select 1 from changed)
            $$
            SQL);
        DB::statement('drop function if exists event_consumer_block_fail(text, bigint, boolean)');
        DB::statement(sprintf(<<<'SQL'
            create or replace function event_consumer_block_fail(p_consumer text, p_failed bigint, p_internal boolean, p_limit integer)
            returns table (failures integer, status text, first_error boolean)
            language sql security definer set search_path = pg_catalog, pg_temp as $$
                with previous as (
                    select b.id, %s as attempts,
                        case when p_internal then not b.internal_error else b.failed_seq <> p_failed or b.failures = 0 end as first_error
                    from public.event_consumer_blocks b
                    where b.company_id = nullif(current_setting('app.company_id', true), '')::uuid and b.consumer = p_consumer
                ), changed as (
                    update public.event_consumer_blocks b set failed_seq = p_failed, failures = p.attempts,
                        status = case when p.attempts >= p_limit then 'stopped' else 'retrying' end,
                        retry_at = case when p.attempts >= p_limit then null else now() + %s end,
                        internal_error = p_internal, updated_at = now()
                    from previous p where b.id = p.id returning b.failures, b.status::text, p.first_error
                ) select * from changed
            $$
            SQL, Backoff::failuresSql('b.failed_seq', 'p_failed', 'b.failures'), Backoff::intervalSql('p.attempts')));
        foreach (['event_consumer_block_insert(uuid, text, xid8, bigint, bigint)', 'event_consumer_block_advance(text, xid8, bigint, bigint)',
            'event_consumer_block_release(text)', 'event_consumer_block_retry(text)', 'event_consumer_block_fail(text, bigint, boolean, integer)'] as $function) {
            DB::statement('revoke all on function '.$function.' from public');
            DB::statement('grant execute on function '.$function.' to '.Roles::APP);
        }

    }

    public function down(): void
    {
        DB::statement('drop function if exists event_consumer_block_positions(text, boolean, integer, integer)');
        foreach (['event_consumer_block_insert(uuid, text, xid8, bigint, bigint)', 'event_consumer_block_advance(text, xid8, bigint, bigint)', 'event_consumer_block_release(text)', 'event_consumer_block_retry(text)', 'event_consumer_block_fail(text, bigint, boolean, integer)'] as $function) {
            DB::statement('drop function if exists '.$function);
        }
        Schema::dropIfExists('event_consumer_blocks');
        DB::statement('drop index if exists domain_events_company_consumer_order');
        DB::statement('drop index if exists domain_events_company_seq_unique');
        DB::statement('create index domain_events_company_id_seq_index on domain_events (company_id, seq)');
    }
};
