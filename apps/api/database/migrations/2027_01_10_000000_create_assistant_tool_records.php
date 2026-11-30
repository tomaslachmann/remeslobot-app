<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paměť nástrojů (CONTEXT: Paměť nástrojů, #1660, dodatek ADR 0040): čistý text výsledků nástrojů tahu, který
 * další tah téhož režimu nad týmž subjektem dostane jako data. Technický log mimo `Actions::run` (ADR 0035):
 * zapisuje ho tah spojením logu a chrání RLS jako `assistant_turn_steps`. Obsahuje osobní údaje, proto krátká
 * retence 14 dní (`retain_until` dává databáze), zaniká s tahem i s firmou. „Zapomeň“ (#1663) a výmaz člověka (TODO(#296))
 * smažou paměť nástrojů celé firmy (retenční role, `ToolMemoryErasure`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_tool_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->uuid('turn_id');
            $table->foreign(['company_id', 'turn_id'])->references(['company_id', 'id'])->on('assistant_turns')->cascadeOnDelete();
            $table->string('subject_type', 32);
            $table->uuid('subject_id');
            $table->string('mode', 16);
            // Zákazník tahu (rozsah daný režimem), jinak null: přehrává se jen při shodě.
            $table->uuid('scope_person_id')->nullable();
            // Krok odpovědi modelu a pořadí volání v ní, jako v `assistant_turn_steps`.
            $table->unsignedInteger('reply_seq');
            $table->unsignedSmallInteger('tool_index');
            $table->string('tool_name', 64);
            $table->jsonb('input');
            $table->text('result');
            $table->boolean('is_error')->default(false);
            $table->string('replay', 16);
            // Čas zápisu dává aplikace (čas výsledku v bloku, cestování v čase v testech a evalech).
            $table->timestampTz('created_at', 6);
            // Konec retence dává databáze, ne hodiny aplikace (jako `model_calls`): 14 dní po 24 hodinách.
            $table->timestampTz('retain_until')->default(DB::raw("now() + interval '336 hours'"))->index();
            // Obnovený tah zapíše totéž volání znovu: řádek se přepíše výsledkem, který model v obnově dostal.
            $table->unique(['turn_id', 'reply_seq', 'tool_index']);
            $table->index(['company_id', 'subject_type', 'subject_id', 'mode']);
        });
        DB::statement("alter table assistant_tool_records add constraint assistant_tool_records_replay_check check (replay in ('full', 'input_only'))");
        // Aplikace smí jen přepsat výsledek téhož volání po obnově tahu (upsert), mazat nesmí.
        CompanyTable::enableUpdatableLogRls('assistant_tool_records', ['input', 'result', 'is_error', 'created_at']);
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_tool_records');
    }
};
