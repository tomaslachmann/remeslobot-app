<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zápis poptávky (#1197, návrh #1196): krátký volný text, který si Bára u zakázky píše a celý přepisuje.
 * Jeden řádek na zakázku: `about` (o co jde) a `open` (co je otevřené a na kom to stojí). Kód text nečte.
 * Patří firmě (RLS, složený cizí klíč na zakázku) a zapisuje se jen akcí v `Actions::run`; předchozí
 * znění zůstává ve vstupu záznamu příkazu (`action_invocations.input`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiry_briefs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Unikát (company_id, job_id) pokrývá i dotaz podle zakázky.
            CompanyTable::foreign($table, 'job_id', 'jobs', index: false);
            $table->text('about');
            $table->text('open');
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz(6);
            $table->unique(['company_id', 'job_id']);
        });
        DB::statement("alter table enquiry_briefs add constraint enquiry_briefs_about_check check (btrim(about) <> '')");
        DB::statement('alter table enquiry_briefs add constraint enquiry_briefs_version_check check (version >= 1)');
        CompanyTable::enableRls('enquiry_briefs');
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiry_briefs');
    }
};
