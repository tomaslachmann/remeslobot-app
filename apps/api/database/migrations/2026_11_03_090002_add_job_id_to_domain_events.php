<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Typovaná vazba události na zakázku (ADR 0038): časová osa zakázky je filtr logu, ne
 * samostatná tabulka. `job_id` plní `EventLog` u událostí s agregátem `job`; složený cizí
 * klíč drží stejnou firmu a index `(company_id, job_id, seq)` řadí časovou osu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_events', function (Blueprint $table) {
            CompanyTable::foreign($table, 'job_id', 'jobs', index: false)->nullable();
            $table->index(['company_id', 'job_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::table('domain_events', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'job_id', 'seq']);
            $table->dropForeign(['company_id', 'job_id']);
            $table->dropColumn('job_id');
        });
    }
};
