<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sloučení dvou záznamů téhož člověka (#1110, datový model §3): starý záznam zůstane a vede
 * z něj přesměrování na výsledný. Člověk se sloučí nejvýš jednou (unikát `from_person_id`),
 * takže ze dvou souběžných sloučení téhož člověka zapíše jen jedno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('person_merges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'from_person_id', 'persons', index: false);
            CompanyTable::foreign($table, 'into_person_id', 'persons');
            // Řemeslník, který sloučení potvrdil; bez cizího klíče na `users`, ať výmaz účtu nic neblokuje.
            $table->uuid('merged_by');
            $table->timestampsTz();
            $table->unique(['company_id', 'from_person_id']);
        });
        DB::statement('alter table person_merges add constraint person_merges_distinct_check check (from_person_id <> into_person_id)');
        CompanyTable::enableRls('person_merges');
    }

    public function down(): void
    {
        Schema::dropIfExists('person_merges');
    }
};
