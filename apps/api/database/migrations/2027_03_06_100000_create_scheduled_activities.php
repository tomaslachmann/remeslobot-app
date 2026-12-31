<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plán pravidelných činností (#2533): jeden řádek na firmu a činnost s obdobím (`scheduled_for`) a časem příštího běhu.
 * Splatné vybírá a zároveň posouvá funkce `scheduled_activities_take`; nahrazuje tři funkce, které firmy hledaly.
 *
 * Stávající firmy dostanou řádek každé činnosti, splatný hned: první běh spočítá skutečný termín kódem činnosti, vypnuté
 * řádek smaže a vyřízené pozná z podnětů, záznamů rozhovoru a klíče balíku. Kurzor přepočtu proto začíná až dneškem.
 * Migrace, která později přidá činnost nebo zapíše dohody mimo události, musí řádky vložit taky.
 */
return new class extends Migration
{
    private const string TAKE = 'scheduled_activities_take(timestamptz, timestamptz, integer)';

    private const array REPLACED = [
        'assistant_briefing_companies(timestamptz, uuid, integer, integer)',
        'memories_learned_companies(timestamptz, uuid, integer)',
        'monthly_pack_companies(timestamptz, text, uuid, integer)',
    ];

    public function up(): void
    {
        Schema::create('scheduled_activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('activity', 32);
            $table->date('scheduled_for');
            $table->timestampTz('run_at')->index();
            $table->timestampsTz();
            $table->unique(['company_id', 'activity']);
        });
        DB::statement("alter table scheduled_activities add constraint scheduled_activities_activity_check check (activity ~ '".Named::PATTERN."')");
        CompanyTable::enableRls('scheduled_activities');
        DB::statement(<<<'SQL'
            create function scheduled_activities_take(at_time timestamptz, retry_at timestamptz, max_rows integer)
            returns table (company_id uuid, activity text)
            language sql volatile security definer set search_path = pg_catalog, pg_temp
            as $$
                with due as materialized (
                    select s.id from public.scheduled_activities s
                    where s.run_at <= at_time
                    order by s.run_at, s.id
                    limit max_rows
                    for update skip locked
                )
                update public.scheduled_activities s set run_at = retry_at
                from due where s.id = due.id
                returning s.company_id, s.activity::text
            $$
            SQL);
        $this->grant(self::TAKE);
        DB::insert(<<<'SQL'
            insert into scheduled_activities (id, company_id, activity, scheduled_for, run_at, created_at, updated_at)
            select gen_random_uuid(), c.id, a.name, a.scheduled_for, clock.at, clock.at, clock.at
            from companies c
            cross join (select ?::timestamptz as at) as clock
            cross join lateral (select (clock.at at time zone c.timezone)::date as today) as local
            cross join lateral (values
                ('briefing', local.today),
                ('learned_week', local.today),
                ('accountant_pack', (date_trunc('month', local.today::timestamp) - interval '1 month')::date)
            ) as a (name, scheduled_for)
            SQL, [now()->toIso8601ZuluString()]);
        DB::statement("insert into event_consumers (name, last_tx_id, last_seq) values ('scheduling.replan', pg_snapshot_xmin(pg_current_snapshot()), 0)");
        foreach (self::REPLACED as $function) {
            DB::statement("drop function {$function}");
        }
    }

    public function down(): void
    {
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
        DB::statement(<<<'SQL'
            create function memories_learned_companies(created_since timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.company_id from (
                    select m.company_id
                    from public.memories m
                    where m.created_at >= created_since and m.forgotten_at is null
                    union
                    select v.company_id
                    from public.rule_versions v
                    where v.confirmed_at >= created_since and v.origin = 'proposal'
                ) c
                where after_id is null or c.company_id > after_id
                order by c.company_id
                limit max_rows
            $$
            SQL);
        DB::statement(<<<'SQL'
            create function monthly_pack_companies(at_time timestamptz, key_prefix text, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                cross join lateral (select at_time at time zone c.timezone as moment) as local
                where (after_id is null or c.id > after_id)
                    and not exists (
                        select 1 from public.action_invocations a
                        where a.company_id = c.id and a.outcome = 'ok'
                            and a.idempotency_key = key_prefix || to_char(date_trunc('month', local.moment) - interval '1 month', 'YYYY-MM-DD')
                    )
                order by c.id
                limit max_rows
            $$
            SQL);
        foreach (self::REPLACED as $function) {
            $this->grant($function);
        }
        DB::table('event_consumers')->where('name', 'scheduling.replan')->delete();
        DB::statement('drop function '.self::TAKE);
        Schema::dropIfExists('scheduled_activities');
    }

    private function grant(string $function): void
    {
        DB::statement("revoke all on function {$function} from public");
        DB::statement("grant execute on function {$function} to ".Roles::APP);
    }
};
