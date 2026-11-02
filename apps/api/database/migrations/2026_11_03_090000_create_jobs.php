<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zakázky a jejich kontaktní osoby (CONTEXT: Zakázka, Stav zakázky, Kontaktní osoba;
 * datový model §4). Zakázka je kořen agregátu: stav, kontaktní osoby i vazba na místnost
 * zákazníka patří k ní a mění se jen akcemi modulu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'customer_person_id', 'persons');
            // Místnost zákazníka (#22): víc zakázek téhož člověka ji sdílí. Doplní ji tok,
            // který místnost založí; zakázka bez místnosti je platná.
            CompanyTable::foreign($table, 'room_id', 'rooms')->nullable();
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
        DB::statement("alter table jobs add constraint jobs_source_channel_check check (source_channel in ('storefront', 'sms', 'email', 'phone', 'share', 'manual'))");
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
            CompanyTable::foreign($table, 'job_id', 'jobs');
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
