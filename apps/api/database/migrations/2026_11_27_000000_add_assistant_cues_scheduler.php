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
        DB::statement("create index assistant_cues_due_idx on assistant_cues (due_at, id) where status = 'pending'");
        DB::statement("create index assistant_cues_clock_day_idx on assistant_cues (company_id, local_date) where kind = 'clock'");
        DB::statement(<<<'SQL'
            create function assistant_cues_due(due_before timestamptz, waking_kinds text[], wake_expired_before timestamptz, oldest_rewake timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select a.company_id, a.id
                from public.assistant_cues a
                where a.status = 'pending'
                    and (a.due_at <= due_before or (a.kind = any(waking_kinds) and a.batched_at is null))
                    and (a.wake_requested_at is null or (a.wake_requested_at <= wake_expired_before and a.due_at >= oldest_rewake))
                order by a.due_at, a.id
                limit max_rows
            $$
            SQL);
        DB::statement(<<<'SQL'
            create function assistant_briefing_companies(at_time timestamptz, after_id uuid, briefings_per_day integer, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                cross join lateral (select (at_time at time zone c.timezone)::date as day) as local
                where (after_id is null or c.id > after_id)
                    and (
                        select count(*) from public.assistant_cues a
                        where a.company_id = c.id and a.kind = 'clock' and a.local_date = local.day
                    ) < briefings_per_day
                order by c.id
                limit max_rows
            $$
            SQL);

        foreach (['assistant_cues_due(timestamptz, text[], timestamptz, timestamptz, integer)', 'assistant_briefing_companies(timestamptz, uuid, integer, integer)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to ".Roles::APP);
        }
    }

    public function down(): void
    {
        DB::statement('drop function assistant_briefing_companies(timestamptz, uuid, integer, integer)');
        DB::statement('drop function assistant_cues_due(timestamptz, text[], timestamptz, timestamptz, integer)');
        DB::statement('drop index assistant_cues_clock_day_idx');
        DB::statement('drop index assistant_cues_due_idx');

        Schema::table('assistant_cues', function (Blueprint $table) {
            $table->dropColumn('wake_requested_at');
        });
    }
};
