<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Znění šablony zprávy schválené firmou (#56): tón šablon (tykání, „připomínka“) převede model jednou a řemeslník ho
 * schválí; od té chvíle je to údaj firmy a za běhu se do něj jen dosazují hodnoty z tvrzení. Firma bez řádku má výchozí
 * znění z kódu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('template_wordings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Jméno modulu šablony v registru `MessageTemplates`.
            $table->string('template', 80);
            // Schválený text se zástupnými místy šablony (`{quote}`).
            $table->text('text');
            $table->timestampsTz();
            $table->unique(['company_id', 'template']);
        });
        CompanyTable::enableRls('template_wordings');
    }

    public function down(): void
    {
        Schema::dropIfExists('template_wordings');
    }
};
