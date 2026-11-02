<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Návrhy a deník parťáka (CONTEXT: Návrh, Krok, Deník; datový model §6, §9.3). Návrh i krok
 * jsou kořeny agregátů (ADR 0038). Druh návrhu, navazující krok, odložený příkaz a subjekt
 * jsou moduly v registru, proto pro ně CHECK není: hodnotu hlídá registr v jediné cestě
 * zápisu (`Actions::run`). Stavy návrhu a druhy kroku jsou jádro a CHECK mají.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('type', 32);
            // Kam návrh patří (místnost, později rozhovor); odkaz ověří modul subjektu.
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->jsonb('payload');
            // SHA-256 kanonického JSON obsahu: podpis zařízení se váže na něj (ADR 0038).
            $table->char('payload_hash', 64);
            $table->string('status', 16)->default('pending');
            $table->boolean('requires_signature')->default(false);
            $table->jsonb('answer')->nullable();
            $table->foreignUuid('answered_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('answered_at')->nullable();
            $table->text('signature')->nullable();
            // Navazující krok bez odpovědi (připomenutí, nabídka zrušení) a kdy přijde na řadu.
            $table->string('follow_up', 32)->nullable();
            $table->timestampTz('follow_up_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->timestampTz('cancel_offered_at')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            // Co exekutor po rozhodnutí udělal (`SettlementOutcome`).
            $table->string('outcome', 16)->nullable();
            $table->timestampTz('settled_at')->nullable();
            $table->string('group_key')->nullable();
            // Původ v tahu parťáka (ADR 0041): klíč `turn:{turn_id}:{krok}:{index}`, párování a verze agenta.
            $table->string('idempotency_key');
            $table->uuid('turn_id')->nullable();
            $table->string('tool_call_id')->nullable();
            $table->string('agent_version', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->unique(['company_id', 'idempotency_key']);
            $table->index(['company_id', 'subject_type', 'subject_id']);
            $table->index(['company_id', 'status']);
        });
        DB::statement("alter table proposals add constraint proposals_status_check check (status in ('pending', 'answered', 'withdrawn', 'cancel_offered'))");
        DB::statement("alter table proposals add constraint proposals_outcome_check check (outcome in ('approved', 'declined', 'answered', 'withdrawn'))");
        DB::statement("alter table proposals add constraint proposals_answer_check check ((status = 'answered') = (answer is not null and answered_at is not null))");
        DB::statement('create index proposals_follow_up_due on proposals (follow_up_at) where follow_up_at is not null');
        CompanyTable::enableRls('proposals');

        // Návrhy, na které přišla řada s navazujícím krokem, napříč firmami (příkaz
        // `proposals:follow-up`). Vrací jen ID; návrh se čte a mění v kontextu jeho firmy pod RLS.
        DB::statement(<<<'SQL'
            create or replace function proposal_follow_ups_due(due_before timestamptz, max_rows integer)
            returns table (company_id uuid, id uuid, follow_up text)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select p.company_id, p.id, p.follow_up::text
                from public.proposals p
                where p.follow_up_at <= due_before
                order by p.follow_up_at, p.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function proposal_follow_ups_due(timestamptz, integer) from public');
        DB::statement('grant execute on function proposal_follow_ups_due(timestamptz, integer) to '.Roles::APP);

        Schema::create('assistant_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('kind', 16);
            $table->string('command_type', 64)->nullable();
            $table->jsonb('result')->nullable();
            CompanyTable::foreign($table, 'proposal_id', 'proposals')->nullable();
            CompanyTable::foreign($table, 'action_invocation_id', 'action_invocations')->nullable();
            $table->uuid('turn_id')->nullable();
            // Den firmy při zápisu (ADR 0038): deník se řadí a seskupuje po dnech.
            $table->date('local_date');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz(6);
            $table->index(['company_id', 'local_date']);
        });
        DB::statement("alter table assistant_steps add constraint assistant_steps_kind_check check (kind in ('did', 'proposed', 'discarded'))");
        CompanyTable::enableRls('assistant_steps');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_steps');
        DB::statement('drop function if exists proposal_follow_ups_due(timestamptz, integer)');
        Schema::dropIfExists('proposals');
    }
};
