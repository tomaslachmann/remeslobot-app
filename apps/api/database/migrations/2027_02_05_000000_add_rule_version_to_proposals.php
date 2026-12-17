<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Podle které dohody krok z myšlení vznikl (#1219, ADR 0044): volitelný odkaz karty na verzi dohody, kterou kód
 * při založení ověřil jako platnou. Verze, ne dohoda: po změně dohody se zahozené kroky staré verze nepočítají.
 * Cizí klíč na verzi téže firmy; verze se nemažou. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            CompanyTable::foreign($table, 'rule_version_id', 'rule_versions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'rule_version_id']);
            $table->dropIndex(['company_id', 'rule_version_id']);
            $table->dropColumn('rule_version_id');
        });
    }
};
