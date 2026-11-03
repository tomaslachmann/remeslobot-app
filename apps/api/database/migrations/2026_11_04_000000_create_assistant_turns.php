<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tahy parťáka a jejich kroky (CONTEXT: Tah, Krok tahu; datový model §6, návrh §6.3). Technické
 * logy mimo `Actions::run` (ADR 0035): zapisuje je tah vlastním spojením a chrání je RLS podle
 * vzoru `model_calls`. Drží jen odkazy a rozhodnutí brány, žádné kopie vstupů a výstupů modelu;
 * po retenci `model_calls` z nich zůstane kostra (ADR 0040), maže je jen retenční role (výmaz #73)
 * a smazání firmy.
 *
 * Režim, druh kroku, spouštěč a stav jsou jádro a CHECK mají celé. Subjekt a rozhodnutí brány
 * jsou moduly v registru, CHECK hlídá jen tvar jména.
 */
return new class extends Migration
{
    private const string MODULE_NAME = Named::PATTERN;

    public function up(): void
    {
        Schema::create('assistant_turns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Log zaniká s firmou (ADR 0040), jako `model_calls`.
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'id']);
            $table->string('mode', 16);
            $table->string('submode', 16)->nullable();
            // Subjekt tahu (místnost, později rozhovor): zámek, fronta a dávkování jsou nad ním.
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->string('trigger', 16);
            // Vstupy tahu: zprávy subjektu po `after_input_id` (bez něj od začátku) až po
            // `last_input_id` včetně, v pořadí subjektu. Další tah bere vstupy po `last_input_id`.
            $table->uuid('after_input_id')->nullable();
            $table->uuid('last_input_id');
            $table->string('agent_version', 64);
            // Model a součty tokenů a ceny z `model_calls` volání tahu: zůstanou i po retenci záznamů (ADR 0040).
            $table->string('model', 64)->nullable();
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_microusd')->default(0);
            $table->string('state', 16);
            // Kolikrát tah vzal job (první běh i každé převzetí po pádu); nad stropem ho tah ukončí zálohou.
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->index(['company_id', 'subject_type', 'subject_id', 'created_at']);
        });
        DB::statement("alter table assistant_turns add constraint assistant_turns_mode_check check (mode in ('tradesman', 'customer', 'phone', 'watcher', 'dictation'))");
        DB::statement("alter table assistant_turns add constraint assistant_turns_submode_check check (submode is null or (mode = 'watcher' and submode = 'background'))");
        DB::statement("alter table assistant_turns add constraint assistant_turns_trigger_check check (trigger in ('message', 'dictation', 'event', 'proposal'))");
        DB::statement("alter table assistant_turns add constraint assistant_turns_state_check check (state in ('running', 'done', 'failed', 'cancelled'))");
        DB::statement("alter table assistant_turns add constraint assistant_turns_subject_type_check check (subject_type ~ '".self::MODULE_NAME."')");
        // Na jeden subjekt běží nejvýš jeden tah, i kdyby zámek fronty vypršel (návrh §1.3, H4).
        DB::statement("create unique index assistant_turns_one_running on assistant_turns (company_id, subject_type, subject_id) where state = 'running'");
        // Skončený tah se už nemění: stav jde jen z `running`, nic jiného po konci.
        DB::unprepared(<<<'SQL'
            create or replace function assistant_turns_finished() returns trigger language plpgsql as $$
            begin
                if old.state <> 'running' then
                    raise exception 'Tah % už skončil (%), měnit ho nejde.', old.id, old.state using errcode = 'check_violation';
                end if;
                return new;
            end
            $$;
            create trigger assistant_turns_finished before update on assistant_turns
                for each row execute function assistant_turns_finished();
            SQL);
        CompanyTable::enableUpdatableLogRls('assistant_turns', ['state', 'attempts', 'error', 'model', 'input_tokens', 'output_tokens', 'cost_microusd', 'updated_at']);

        Schema::create('assistant_turn_steps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'id']);
            $table->uuid('turn_id');
            $table->foreign(['company_id', 'turn_id'])->references(['company_id', 'id'])->on('assistant_turns')->cascadeOnDelete();
            // Pořadí kroku v tahu; `seq` kroku `model_reply` je „krok“ v klíči `turn:{turn_id}:{krok}:{index}`.
            $table->unsignedInteger('seq');
            $table->string('kind', 16);
            // Krok odpovědi modelu a pořadí volání v ní, ke kterému krok nástroje patří.
            $table->unsignedInteger('reply_seq')->nullable();
            $table->unsignedSmallInteger('tool_index')->nullable();
            // Odkazy bez cizích klíčů: odkazovaný záznam má vlastní retenci a výmaz, kostra zůstane.
            $table->uuid('model_call_id')->nullable();
            $table->uuid('action_invocation_id')->nullable();
            $table->uuid('proposal_id')->nullable();
            $table->string('tool_name', 64)->nullable();
            $table->string('tool_call_id')->nullable();
            $table->string('gate_decision', 32)->nullable();
            $table->text('gate_reason')->nullable();
            $table->boolean('is_error')->default(false);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->unique(['turn_id', 'seq']);
            // Rozhodnutí brány i výsledek nástroje jsou u každého volání nejvýš jednou.
            $table->unique(['turn_id', 'kind', 'reply_seq', 'tool_index']);
        });
        DB::statement("alter table assistant_turn_steps add constraint assistant_turn_steps_kind_check check (kind in ('model_reply', 'gate_decision', 'tool_call', 'tool_result', 'proposal', 'event'))");
        DB::statement("alter table assistant_turn_steps add constraint assistant_turn_steps_reply_check check ((kind = 'model_reply') = (model_call_id is not null) and (kind in ('gate_decision', 'tool_call', 'tool_result')) = (reply_seq is not null and tool_index is not null))");
        DB::statement("alter table assistant_turn_steps add constraint assistant_turn_steps_gate_check check ((kind = 'gate_decision') = (gate_decision is not null) and gate_decision ~ '".self::MODULE_NAME."')");
        CompanyTable::enableLogRls('assistant_turn_steps');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_turn_steps');
        Schema::dropIfExists('assistant_turns');
        DB::statement('drop function if exists assistant_turns_finished()');
    }
};
