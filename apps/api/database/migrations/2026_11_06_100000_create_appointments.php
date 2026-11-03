<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Termíny a jejich části (CONTEXT: Termín, Druh termínu; datový model §4, §9.1; ADR 0038).
 * Termín je kořen agregátu; části (`appointment_days`) jsou jeho dny, vícedenní práce jich má víc.
 *
 * Souběh drží databáze (rozhodnutí zakladatele 3 v #27):
 * - domluvené části jednoho pracovníka se nepřekrývají (`EXCLUDE` jen nad `state = 'agreed'`);
 * - čekající části se navzájem neblokují, ale nová čekající část nesmí překrýt domluvenou
 *   (kromě termínu, který přesouvá). Hlídá to trigger pod zámkem pracovníka: zámek bere každý
 *   zápis části, takže podržení a souběžné potvrzení jdou za sebou a druhé vidí první;
 * - stav části je kopie stavu termínu, kterou drží triggery (partial `EXCLUDE` nevidí jinou tabulku).
 * Jak to drží (EXCLUDE jen nad domluvenými, hlídač a kopie stavu triggery) je moje rozhodnutí
 * (implementace), viz upřesnění ADR 0038 z #27.
 *
 * Výčty mají CHECK se zmrazeným seznamem jako ostatní výčty jádra; soulad s kódem hlídá
 * `AppointmentsSchemaTest`. Časovač je modul v registru, proto jen tvar jména.
 */
return new class extends Migration
{
    private const string AWAITING = "('awaiting_tradesman', 'awaiting_customer')";

    public function up(): void
    {
        // Rovnost `uuid` v GiST indexu EXCLUDE. Rozšíření je „trusted“, založí ho vlastník databáze.
        DB::statement('create extension if not exists btree_gist');

        Schema::create('appointments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs');
            // Pracovník je aktivní člen firmy; na `(company_id, id, worker_user_id)` míří části.
            $table->uuid('worker_user_id');
            $table->foreign(['company_id', 'worker_user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('state', 24);
            $table->string('proposed_by', 16);
            // Lhůta na potvrzení čekajícího termínu (12:00 dalšího pracovního dne), od kdy běží
            // (poslední nový čas) a kdy ji řemeslník jednou prodloužil odpovědí „Ještě počkat“.
            $table->timestampTz('hold_expires_at')->nullable();
            $table->timestampTz('hold_started_at')->nullable();
            $table->timestampTz('hold_extended_at')->nullable();
            // Další časovač (`AppointmentTimers`) a kdy přijde na řadu.
            $table->string('timer', 32)->nullable();
            $table->timestampTz('timer_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->timestampTz('escalated_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            // Přesun domluveného termínu je nový termín, který původní nahradí až po potvrzení.
            $table->uuid('replaces_appointment_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->unique(['company_id', 'id', 'worker_user_id']);
            $table->index(['company_id', 'worker_user_id']);
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->foreign(['company_id', 'replaces_appointment_id'])->references(['company_id', 'id'])->on('appointments')->restrictOnDelete();
        });
        DB::statement("alter table appointments add constraint appointments_kind_check check (kind in ('survey', 'work'))");
        DB::statement("alter table appointments add constraint appointments_state_check check (state in ('awaiting_tradesman', 'awaiting_customer', 'agreed', 'released', 'cancelled'))");
        DB::statement("alter table appointments add constraint appointments_proposed_by_check check (proposed_by in ('customer', 'assistant', 'tradesman'))");
        DB::statement("alter table appointments add constraint appointments_end_reason_check check (end_reason in ('expired', 'unconfirmed', 'declined', 'released', 'withdrawn', 'original_cancelled', 'lost_collision', 'cancelled', 'superseded'))");
        DB::statement("alter table appointments add constraint appointments_end_reason_required_check check ((state in ('released', 'cancelled')) = (end_reason is not null))");
        DB::statement('alter table appointments add constraint appointments_hold_check check (state not in '.self::AWAITING.' or (hold_expires_at is not null and hold_started_at is not null))');
        DB::statement("alter table appointments add constraint appointments_timer_name_check check (timer ~ '".Named::PATTERN."')");
        DB::statement('alter table appointments add constraint appointments_timer_check check ((timer is null) = (timer_at is null))');
        DB::statement('alter table appointments add constraint appointments_version_check check (version >= 1)');
        DB::statement('create index appointments_timer_due on appointments (timer_at) where timer_at is not null');
        // Jeden čekající přesun domluveného termínu; aplikace to hlídá pod zámkem původního, tohle je pojistka.
        DB::statement('create unique index appointments_one_pending_reschedule on appointments (company_id, replaces_appointment_id) where state in '.self::AWAITING);
        CompanyTable::enableRls('appointments');

        Schema::create('appointment_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('appointment_id');
            $table->uuid('worker_user_id');
            $table->foreign(['company_id', 'appointment_id', 'worker_user_id'])
                ->references(['company_id', 'id', 'worker_user_id'])->on('appointments')->restrictOnDelete();
            $table->index(['company_id', 'appointment_id']);
            // Den firmy při zápisu (ADR 0038).
            $table->date('local_date');
            $table->string('state', 24);
            $table->timestampsTz();
        });
        DB::statement('alter table appointment_days add column during tstzrange not null');
        DB::statement('alter table appointment_days add constraint appointment_days_during_check check (not isempty(during) and lower_inc(during) and not upper_inc(during) and not lower_inf(during) and not upper_inf(during))');
        DB::statement('create index appointment_days_worker_during on appointment_days using gist (company_id, worker_user_id, during)');
        DB::statement("alter table appointment_days add constraint appointment_days_agreed_overlap exclude using gist (company_id with =, worker_user_id with =, during with &&) where (state = 'agreed')");
        CompanyTable::enableRls('appointment_days');

        $this->triggers();
        $this->timersFunction();
    }

    private function triggers(): void
    {
        // Část převezme stav svého termínu a pod zámkem pracovníka ověří, že čekající část
        // nepřekryje domluvenou (kromě přesouvaného termínu). Chyba má kód exclusion_violation
        // jako EXCLUDE, aby ji akce odmítla stejně.
        DB::statement(<<<'SQL'
            create or replace function appointment_days_guard() returns trigger language plpgsql as $$
            declare
                parent record;
            begin
                select a.state, a.replaces_appointment_id into parent
                from appointments a
                where a.company_id = new.company_id and a.id = new.appointment_id;
                -- Cizí nebo chybějící termín odmítne až složený cizí klíč.
                if found then
                    new.state := parent.state;
                end if;
                perform pg_advisory_xact_lock(hashtextextended('appointment_days:' || new.company_id::text || ':' || new.worker_user_id::text, 0));
                if new.state in ('awaiting_tradesman', 'awaiting_customer') and exists (
                    select 1 from appointment_days d
                    where d.company_id = new.company_id
                        and d.worker_user_id = new.worker_user_id
                        and d.state = 'agreed'
                        and d.during && new.during
                        and d.appointment_id <> new.appointment_id
                        and d.appointment_id is distinct from parent.replaces_appointment_id
                ) then
                    raise exception 'appointment_days_agreed_overlap' using errcode = 'exclusion_violation',
                        detail = 'Čekající termín překrývá domluvený termín pracovníka.';
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger appointment_days_guard before insert or update on appointment_days for each row execute function appointment_days_guard()');

        DB::statement(<<<'SQL'
            create or replace function appointments_state_to_days() returns trigger language plpgsql as $$
            begin
                update appointment_days set state = new.state, updated_at = now()
                where company_id = new.company_id and appointment_id = new.id;
                return null;
            end
            $$
            SQL);
        DB::statement('create trigger appointments_state_to_days after update of state on appointments for each row when (old.state is distinct from new.state) execute function appointments_state_to_days()');
    }

    /** Termíny, na které přišla řada s časovačem, napříč firmami. Vrací jen ID a časovač; termín se mění akcí firmy. */
    private function timersFunction(): void
    {
        DB::statement(<<<'SQL'
            create or replace function appointment_timers_due(due_before timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid, timer text, timer_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select a.company_id, a.id, a.timer::text, a.timer_at
                from public.appointments a
                where a.timer_at <= due_before
                order by a.timer_at, a.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function appointment_timers_due(timestamptz, integer) from public');
        DB::statement('grant execute on function appointment_timers_due(timestamptz, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function if exists appointment_timers_due(timestamptz, integer)');
        Schema::dropIfExists('appointment_days');
        Schema::dropIfExists('appointments');
        DB::statement('drop function if exists appointment_days_guard()');
        DB::statement('drop function if exists appointments_state_to_days()');
        // btree_gist zůstává: rozšíření může používat i jiná tabulka a nic nestojí.
    }
};
