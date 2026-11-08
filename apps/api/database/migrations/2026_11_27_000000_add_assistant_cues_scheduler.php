<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_cues', function (Blueprint $table) {
            $table->timestampTz('wake_requested_at', 6)->nullable();
        });
        DB::statement("create index assistant_cues_due_idx on assistant_cues (due_at, id) where status = 'pending' and wake_requested_at is null");
        DB::statement(<<<'SQL'
            create function assistant_cues_due(due_before timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select a.company_id, a.id
                from public.assistant_cues a
                where a.status = 'pending' and a.wake_requested_at is null
                    and (a.due_at <= due_before or (a.kind = 'event' and a.batched_at is null))
                order by a.due_at, a.id
                limit max_rows
            $$
            SQL);
        DB::statement(<<<'SQL'
            create function assistant_briefing_companies(at_time timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                cross join lateral (select (at_time at time zone c.timezone)::date::text as day) as local
                where (after_id is null or c.id > after_id)
                    and exists (
                        select 1 from (values ('morning'), ('evening')) as period(name)
                        where not exists (
                            select 1 from public.assistant_cues a
                            where a.company_id = c.id and a.kind = 'clock'
                                and a.source_ref = 'briefing:' || period.name || ':' || local.day
                        )
                    )
                order by c.id
                limit max_rows
            $$
            SQL);

        foreach (['assistant_cues_due(timestamptz, integer)', 'assistant_briefing_companies(timestamptz, uuid, integer)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to ".Roles::APP);
        }
    }

    public function down(): void
    {
        DB::statement('drop function assistant_briefing_companies(timestamptz, uuid, integer)');
        DB::statement('drop function assistant_cues_due(timestamptz, integer)');
        DB::statement('drop index assistant_cues_due_idx');

        Schema::table('assistant_cues', function (Blueprint $table) {
            $table->dropColumn('wake_requested_at');
        });
    }
};
