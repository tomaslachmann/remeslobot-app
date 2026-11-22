<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odkazy do portálu (#34, ADR 0047): jeden odkaz patří jedné zakázce a jednomu příjemci (zákazník
 * nebo kontaktní osoba). Token z URL se neukládá, jen jeho SHA-256; odvolání je `revoked_at`.
 * Firmu k tokenu najde jen úzká funkce (vrací jen ID firmy), odkaz se pak čte pod RLS firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'job_id', 'jobs');
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table portal_links add constraint portal_links_token_hash_check check (token_hash ~ '^[0-9a-f]{64}$')");
        CompanyTable::enableRls('portal_links');

        UserTable::lookupFunction('find_company_id_by_portal_token', <<<'SQL'
            select company_id from public.portal_links where token_hash = $1
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.find_company_id_by_portal_token(text)');
        Schema::dropIfExists('portal_links');
    }
};
