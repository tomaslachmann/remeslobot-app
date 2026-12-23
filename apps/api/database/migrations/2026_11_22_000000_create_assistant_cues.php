<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Podněty k zamyšlení parťáka (CONTEXT: Podnět, ADR 0044; #222). Jen ID a kódy, žádné osobní údaje.
 * UNIQUE na zdroj drží idempotenci: tatáž událost, časovač nebo „podívej se znovu“ založí jeden
 * podnět. `subject_id` je ID místnosti, zakázky nebo firmy podle druhu, proto bez cizího klíče.
 *
 * Výmaz člověka maže podněty nad jeho subjekty (krok `assistant_thinking`, #298). TODO(#298): retence podnětů.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_cues', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('subject_type', 16);
            $table->uuid('subject_id');
            $table->string('kind', 16);
            // Zdroj podnětu v rámci druhu: u `event` ID události v logu.
            $table->string('source_ref', 128);
            $table->timestampTz('due_at', 6);
            $table->string('status', 16);
            $table->string('drop_reason', 64)->nullable();
            CompanyTable::foreign($table, 'merged_into', 'assistant_cues')->nullable();
            // Tah je technický log s vlastní retencí a výmazem, proto bez cizího klíče (jako `proposals.turn_id`).
            $table->uuid('turn_id')->nullable();
            $table->date('local_date');
            $table->timestampsTz(6);
            $table->unique(['company_id', 'kind', 'source_ref']);
            $table->index(['company_id', 'subject_type', 'subject_id', 'status']);
        });
        DB::statement("alter table assistant_cues add constraint assistant_cues_subject_type_check check (subject_type in ('room', 'job', 'company'))");
        DB::statement("alter table assistant_cues add constraint assistant_cues_kind_check check (kind in ('event', 'timer', 'revisit', 'clock'))");
        DB::statement("alter table assistant_cues add constraint assistant_cues_status_check check (status in ('pending', 'merged', 'thought', 'dropped'))");
        DB::statement("alter table assistant_cues add constraint assistant_cues_dropped_check check ((status = 'dropped') = (drop_reason is not null))");
        DB::statement("alter table assistant_cues add constraint assistant_cues_merged_check check ((status = 'merged') = (merged_into is not null))");
        CompanyTable::enableRls('assistant_cues');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_cues');
    }
};
