<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paměť (CONTEXT: Paměť; návrh `system-nad-agentem.md` §4.1–4.4, datový model §3; #284): co Bára
 * ví o člověku, o zakázce, o řemeslníkovi, nebo bez vazby, s původem. Patří firmě (RLS, složené
 * cizí klíče na člověka, zakázku i nahrazenou paměť).
 *
 * Subjekt je výčet `subject_type` se sloupci `person_id`, `job_id` a `user_id`; CHECK hlídá, že
 * sloupec je vyplněný právě u svého druhu. Paměť o řemeslníkovi patří konkrétnímu členovi firmy
 * (`user_id`, složený klíč na členství), aby se „mezi 12 a 13 má klid“ jednoho člena nevybavilo
 * v rozhovoru druhého; paměť bez vazby je společná firmě. Oprava je nový řádek se `supersedes_id` a stará paměť dostane
 * `forgotten_at`. „Tohle zapomeň“ navíc vyprázdní `text`: zůstane kostra (`forgotten_at`, subjekt,
 * `kind`). `text_tsv` je generovaný sloupec nad `text`, takže se vyprázdní s ním a nejde ho
 * zapomenout zvlášť. `invocation_id` je záznam příkazu, který paměť zapsal (složený cizí klíč ve
 * firmě): zapomenutí podle něj vyprázdní i vstup příkazu s textem.
 *
 * Hledání (#841, #851): `text_tsv` a trigramový index jsou ve výrazu `f_unaccent(lower(text))`,
 * přesně jak ho skládá `App\Support\Search\TextMatch`. Generovaný sloupec smí jen neměnné funkce:
 * `f_unaccent` je `IMMUTABLE` (migrace `add_text_search`) a `to_tsvector` má slovník napevno.
 *
 * Výčty (`subject_type`, `kind`, `origin`) jsou jádro a mají CHECK se zmrazeným seznamem; soulad
 * s kódem hlídá `MemoriesIsolationTest`.
 *
 * TODO(#73): výmaz člověka musí smazat i jeho paměti a paměti jeho zakázek v téže transakci
 * (ADR 0040) a vyprázdnit vstup příkazů, které je zapsaly. Mazaná paměť může mít nástupce
 * (opravu k jinému subjektu): tomu musí výmaz nejdřív odpojit `supersedes_id`, jinak ho cizí
 * klíč zastaví. Cizí klíč na člověka výmaz do té doby zastaví celý, tiše nic nezůstane.
 * Paměť o členovi firmy (`user_id`) žije do smazání účtu (návrh §4.4): výmaz účtu ji musí
 * smazat stejně, do té doby ho zastaví cizí klíč na členství.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('subject_type', 16);
            CompanyTable::foreign($table, 'person_id', 'persons')->nullable();
            CompanyTable::foreign($table, 'job_id', 'jobs')->nullable();
            // Řemeslník, o kterém paměť je: člen téže firmy.
            $table->uuid('user_id')->nullable();
            $table->index(['company_id', 'user_id']);
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->string('kind', 16);
            $table->text('text')->nullable();
            $table->string('origin', 16);
            // Odkud paměť přišla (záznam rozhovoru, otázka řemeslníkovi); polymorfní, bez cizího klíče.
            $table->uuid('origin_ref')->nullable();
            $table->timestampTz('valid_until', 6)->nullable();
            $table->uuid('supersedes_id')->nullable();
            $table->timestampTz('forgotten_at', 6)->nullable();
            CompanyTable::foreign($table, 'invocation_id', 'action_invocations')->nullable();
            $table->timestampsTz(6);
            // Paměť opraví nejvýš jedna nová paměť.
            $table->unique(['company_id', 'supersedes_id']);
        });
        Schema::table('memories', function (Blueprint $table) {
            $table->foreign(['company_id', 'supersedes_id'])->references(['company_id', 'id'])->on('memories')->restrictOnDelete();
        });
        DB::statement("alter table memories add constraint memories_subject_type_check check (subject_type in ('person', 'job', 'tradesman', 'none'))");
        DB::statement("alter table memories add constraint memories_subject_check check ((person_id is not null) = (subject_type = 'person') and (job_id is not null) = (subject_type = 'job') and (user_id is not null) = (subject_type = 'tradesman'))");
        DB::statement("alter table memories add constraint memories_kind_check check (kind in ('fact', 'preference', 'vocabulary'))");
        DB::statement("alter table memories add constraint memories_origin_check check (origin in ('said', 'observed', 'onboarding', 'from_customer'))");
        // Text smí chybět jen zapomenuté paměti; paměť, kterou Bára drží, text má. `text is not null`
        // je tu výslovně: `btrim(null) <> ''` je `null` a CHECK by drženou paměť bez textu pustil.
        DB::statement("alter table memories add constraint memories_text_check check ((text is null and forgotten_at is not null) or (text is not null and btrim(text) <> ''))");
        DB::statement("alter table memories add column text_tsv tsvector generated always as (to_tsvector('simple'::regconfig, f_unaccent(lower(text)))) stored");
        DB::statement('create index memories_text_tsv_idx on memories using gin (text_tsv)');
        DB::statement('create index memories_text_trgm_idx on memories using gin (f_unaccent(lower(text)) gin_trgm_ops)');
        CompanyTable::enableRls('memories');
    }

    public function down(): void
    {
        Schema::dropIfExists('memories');
    }
};
