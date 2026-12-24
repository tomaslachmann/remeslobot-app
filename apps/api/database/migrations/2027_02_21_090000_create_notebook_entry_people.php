<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O kom je záznam Zápisníku (#1569, zakladatel 24. 12. 2026): lidé téže firmy, které záznam jmenuje nebo kterých se týká.
 * Podle nich výmaz člověka najde i záznam bez zakázky. Zapisují ji jen akce v `Actions::run` (RLS); starší záznamy
 * vazbu nemají a nedoplňuje se.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notebook_entry_people', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'entry_id', 'notebook_entries', index: false);
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->unique(['company_id', 'entry_id', 'person_id']);
        });
        CompanyTable::enableRls('notebook_entry_people');
    }

    public function down(): void
    {
        Schema::dropIfExists('notebook_entry_people');
    }
};
