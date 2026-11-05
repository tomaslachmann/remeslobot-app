<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Diktát, jeho okna a finální segmenty přepisu (CONTEXT: Diktát, Okno diktátu, Segment přepisu;
 * ADR 0042, návrh §3.1; #268). `dictations` drží blok mezi okny (stav slotů jako JSON), pořadí
 * oken (`last_seq`) a živost (počet živých oken, začátek); `dictation_windows` přijatá okna
 * podle `seq`; `dictation_segments` finální segmenty v pořadí, v jakém je server poprvé dostal.
 *
 * Segmenty a zbytek okna jsou text diktátu (osobní údaje, ADR 0040).
 * TODO(#73): retence a výmaz textu diktátu; lhůtu zatím nikdo nerozhodl.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dictations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Kdo diktuje; bez cizího klíče na `users`, ať výmaz účtu nic neblokuje.
            $table->uuid('user_id');
            $table->timestampTz('started_at', 6);
            // `seq` posledního přijatého okna; okno s nižším nebo stejným se zahodí.
            $table->unsignedInteger('last_seq')->default(0);
            // Okna zpracovaná živě (s modelem); po 40 živost končí.
            $table->unsignedSmallInteger('live_windows')->default(0);
            // Kolik segmentů už model viděl v živém okně; další jsou pro něj nové.
            $table->unsignedInteger('seen_segments')->default(0);
            $table->jsonb('block');
            // Otevřené opravy, které jmenovaly víc slotů (OpenCorrection); po domluvení z nich jsou otázky.
            $table->jsonb('corrections')->default('[]');
            // Co finální průchod do slotů nedal (`remainder`).
            $table->text('remainder')->nullable();
            // Otázky po domluvení; `null`, dokud diktát neskončil.
            $table->jsonb('questions')->nullable();
            $table->timestampTz('finished_at', 6)->nullable();
            $table->timestampsTz();
            $table->index(['company_id', 'user_id']);
        });
        DB::statement("alter table dictations add constraint dictations_block_check check (jsonb_typeof(block) = 'object')");
        DB::statement("alter table dictations add constraint dictations_corrections_check check (jsonb_typeof(corrections) = 'array')");
        DB::statement("alter table dictations add constraint dictations_questions_check check ((questions is null or jsonb_typeof(questions) = 'array') and (questions is null) = (finished_at is null))");
        CompanyTable::enableRls('dictations');

        Schema::create('dictation_windows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'dictation_id', 'dictations', index: false);
            $table->unsignedInteger('seq');
            // Přijaté během živosti, nebo po jejím konci jen pro finální průchod.
            $table->boolean('live');
            // Co se s oknem stalo (WindowOutcome): zpracované modelem, beze změny, mimo živost.
            $table->string('outcome', 16);
            // Tah okna (technický log s vlastní retencí, proto bez cizího klíče).
            $table->uuid('turn_id')->nullable();
            // Co model z okna do slotů nedal (`remainder`).
            $table->text('remainder')->nullable();
            $table->timestampTz('received_at', 6);
            $table->timestampsTz();
            $table->unique(['company_id', 'dictation_id', 'seq']);
        });
        DB::statement('alter table dictation_windows add constraint dictation_windows_seq_check check (seq >= 1)');
        DB::statement('alter table dictation_windows add constraint dictation_windows_live_check check (live or (turn_id is null and remainder is null))');
        DB::statement("alter table dictation_windows add constraint dictation_windows_outcome_check check (outcome in ('processed', 'unchanged', 'not_live') and (outcome = 'processed') = (turn_id is not null))");
        CompanyTable::enableRls('dictation_windows');

        Schema::create('dictation_segments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'dictation_id', 'dictations', index: false);
            // `seq` okna, které segment přineslo. Segment se uloží dřív, než okno doběhne (i když
            // model selže), proto bez cizího klíče na okno.
            $table->unsignedInteger('seq');
            // `segment_id` od providera přepisu; na něj odkazuje oprava slotu.
            $table->string('segment_id', 128);
            // Pořadí v diktátu od 0: rozhoduje, jestli segment přišel až po ztuhnutí slotu.
            $table->unsignedInteger('position');
            $table->text('content');
            $table->unsignedInteger('start_ms');
            $table->unsignedInteger('end_ms');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->unique(['company_id', 'dictation_id', 'segment_id']);
            $table->unique(['company_id', 'dictation_id', 'position']);
        });
        DB::statement('alter table dictation_segments add constraint dictation_segments_time_check check (end_ms >= start_ms)');
        CompanyTable::enableRls('dictation_segments');
    }

    public function down(): void
    {
        Schema::dropIfExists('dictation_segments');
        Schema::dropIfExists('dictation_windows');
        Schema::dropIfExists('dictations');
    }
};
