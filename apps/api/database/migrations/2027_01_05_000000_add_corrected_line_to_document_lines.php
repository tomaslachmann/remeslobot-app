<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Položka dobropisu odkazuje na položku faktury, kterou opravuje (#54, rozhodnutí orchestrátora 23. 11. 2026):
 * strop opravy se hlídá po položkách napříč všemi dobropisy faktury a dobropis se počítá jako rozdíl faktury před
 * opravou a po ní. Odkaz je v téže firmě (složený cizí klíč) a jde do pečeti s položkou. Položka faktury ho nemá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_lines', function (Blueprint $table) {
            CompanyTable::foreign($table, 'corrected_line_id', 'document_lines')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_lines', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'corrected_line_id']);
            $table->dropIndex(['company_id', 'corrected_line_id']);
            $table->dropColumn('corrected_line_id');
        });
    }
};
