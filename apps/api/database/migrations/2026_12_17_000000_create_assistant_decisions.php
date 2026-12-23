<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rozhodnutí myslícího tahu (CONTEXT: Rozhodnutí, ADR 0044; #224): každý tah Hlídače skončí právě
 * jedním (`unique (company_id, turn_id)`), aby Bára příště viděla, co už rozhodla. Jen ID a kódy,
 * žádný volný text kromě krátké poznámky, kterou nástroje zatím nenaplňují.
 *
 * Retence jako tahy (ADR 0040): odkazy na tah, krok a návrh jsou bez cizích klíčů, protože odkazovaný
 * záznam má vlastní retenci a výmaz; řádky zanikají se smazáním firmy a výmaz člověka maže
 * rozhodnutí s jeho subjektem (#298). Zapisuje je jen akce (RLS), na rozdíl od logu tahů.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_decisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'id']);
            $table->uuid('turn_id');
            // ID místnosti, zakázky nebo firmy podle druhu, proto bez cizího klíče (jako `assistant_cues`).
            $table->string('subject_type', 16);
            $table->uuid('subject_id');
            $table->string('kind', 16);
            $table->string('reason', 32);
            $table->string('note', 500)->nullable();
            $table->timestampTz('revisit_at', 6)->nullable();
            $table->uuid('step_id')->nullable();
            $table->uuid('proposal_id')->nullable();
            // Den firmy rozhodnutí; u `revisit` den, kdy přijde řada na odložený podnět. Deník skládá mlčení za den
            // podle `created_at` v pásmu firmy, ne podle tohohle sloupce (#197).
            $table->date('local_date');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->unique(['company_id', 'turn_id']);
            $table->index(['company_id', 'subject_type', 'subject_id', 'created_at']);
        });
        DB::statement("alter table assistant_decisions add constraint assistant_decisions_subject_type_check check (subject_type in ('room', 'job', 'company'))");
        DB::statement("alter table assistant_decisions add constraint assistant_decisions_kind_check check (kind in ('acted', 'revisit', 'silent'))");
        DB::statement("alter table assistant_decisions add constraint assistant_decisions_reason_check check (reason in ('nothing_new', 'already_handled', 'waiting_for_customer', 'waiting_for_tradesman', 'outside_hours', 'agreement_forbids', 'no_decision', 'other'))");
        DB::statement("alter table assistant_decisions add constraint assistant_decisions_revisit_check check ((kind = 'revisit') = (revisit_at is not null))");
        CompanyTable::enableRls('assistant_decisions');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_decisions');
    }
};
