<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doklad na člověka bez zakázky (ADR 0002: faktura může existovat i bez zakázky; story #1659, #1884). Doklad patří
 * buď zakázce, nebo přímo člověku téže firmy, nikdy oběma ani žádnému: zákazníka pak čte `DocumentCustomer`
 * z jediného místa. Před pilotem nejsou data, proto bez backfillu. Kdo smí na člověka vzniknout (typ dokladu),
 * řeší #1885.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            CompanyTable::foreign($table, 'person_id', 'persons')->nullable();
        });
        DB::statement('alter table documents alter column job_id drop not null');
        DB::statement('alter table documents add constraint documents_customer_check check (num_nonnulls(job_id, person_id) = 1)');
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_customer_check');
        DB::statement('alter table documents alter column job_id set not null');
        // Cizí klíč i index na `(company_id, person_id)` zmizí se sloupcem.
        DB::statement('alter table documents drop column person_id');
    }
};
