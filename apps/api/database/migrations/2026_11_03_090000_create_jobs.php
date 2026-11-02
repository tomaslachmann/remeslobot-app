<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zakázky a jejich kontaktní osoby (CONTEXT: Zakázka, Stav zakázky, Kontaktní osoba;
 * datový model §4). Zakázka je kořen agregátu: stav a kontaktní osoby k ní patří a mění
 * se jen akcemi modulu. Kapitola místnosti (`room_messages.job_id`) přidává navazující
 * migrace; místnost se k zakázce neváže sloupcem, protože je unikátní na člověka.
 *
 * Výčty stavu a důvodu uzavření mají CHECK jako ostatní výčty jádra. Seznamy jsou tu
 * zmrazené, migrace nevolá doménový kód; že odpovídají `JobStatus`, `CloseReason`
 * a `JobStatusPolicy`, hlídá `JobsSchemaTest`. Seznam `CloseReason` je otevřená otázka
 * zakladatele: jeho změna znamená novou migraci CHECKu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'customer_person_id', 'persons');
            $table->string('title');
            // Zatím text; strukturovanou adresu a polohu přidá #143.
            $table->text('job_site_address')->nullable();
            $table->string('status', 16);
            $table->boolean('status_overridden')->default(false);
            $table->string('close_reason', 32)->nullable();
            // Volná poznámka k důvodu; do události nepatří (ADR 0040).
            $table->text('close_note')->nullable();
            $table->string('source_channel', 16);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->index(['company_id', 'status']);
        });
        DB::statement("alter table jobs add constraint jobs_status_check check (status in ('enquiry', 'quoted', 'agreed', 'in_progress', 'completed', 'lost', 'cancelled'))");
        // Zdroj je jméno z `JobSources` (kanál z registru Rooms.Channels, nebo ruční založení); ověřuje akce.
        // CHECK by opisoval registry a nový kanál by vyžadoval migraci, proto tu není.
        DB::statement("alter table jobs add constraint jobs_close_reason_check check (close_reason is null or close_reason in ('customer_rejected', 'customer_unresponsive', 'price', 'customer_cancelled', 'company_cancelled', 'other'))");
        // Ztracená a zrušená zakázka má důvod, otevřená ani dokončená ne. Poznámka patří
        // jen k uzavřené zakázce.
        DB::statement("alter table jobs add constraint jobs_close_reason_required_check check ((status in ('lost', 'cancelled')) = (close_reason is not null))");
        DB::statement("alter table jobs add constraint jobs_close_note_check check (close_note is null or status in ('lost', 'cancelled'))");
        DB::statement("alter table jobs add constraint jobs_title_check check (btrim(title) <> '')");
        DB::statement('alter table jobs add constraint jobs_version_check check (version >= 1)');
        CompanyTable::enableRls('jobs');

        Schema::create('job_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Unikát (company_id, job_id, person_id) pokrývá i dotaz podle zakázky.
            CompanyTable::foreign($table, 'job_id', 'jobs', index: false);
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->text('note')->nullable();
            $table->timestampsTz();
            $table->unique(['company_id', 'job_id', 'person_id']);
        });
        CompanyTable::enableRls('job_contacts');
    }

    public function down(): void
    {
        Schema::dropIfExists('job_contacts');
        Schema::dropIfExists('jobs');
    }
};
