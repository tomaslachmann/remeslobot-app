<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doklady, které odkaz na člověka ukazuje dál i po přiřazení k zakázce (#1918, dodatek ADR 0047): přiřazení dokladu
 * bez zakázky k zakázce sem zapíše jeho vystavené doklady pro každý neodvolaný odkaz na téhož člověka. Vazba je na
 * odkaz, takže při sloučení lidí jde s odkazem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_link_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'portal_link_id', 'portal_links', index: false);
            CompanyTable::foreign($table, 'document_id', 'documents');
            $table->timestampTz('created_at');
            $table->unique(['company_id', 'portal_link_id', 'document_id']);
        });
        CompanyTable::enableRls('portal_link_documents');
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_link_documents');
    }
};
