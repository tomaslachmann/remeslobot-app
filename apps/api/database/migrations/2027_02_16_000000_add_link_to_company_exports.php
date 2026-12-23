<?php

use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odkaz na balík pro účetní (#1626): otisk (SHA-256) tokenu z adresy, kterou účetní dostane e-mailem. Token sám se
 * neukládá (vzor `portal_links`, ADR 0047). Firmu k tokenu najde jen úzká funkce, export se pak čte pod RLS firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_exports', function (Blueprint $table) {
            $table->char('link_token_hash', 64)->nullable()->unique();
        });
        DB::statement("alter table company_exports add constraint company_exports_link_token_hash_check check (link_token_hash ~ '^[0-9a-f]{64}$')");
        UserTable::lookupFunction('find_company_id_by_export_token', <<<'SQL'
            select company_id from public.company_exports where link_token_hash = $1
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.find_company_id_by_export_token(text)');
        Schema::table('company_exports', function (Blueprint $table) {
            $table->dropColumn('link_token_hash');
        });
    }
};
