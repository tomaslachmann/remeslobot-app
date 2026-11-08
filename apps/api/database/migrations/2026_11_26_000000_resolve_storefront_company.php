<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Veřejný slug určí kontext firmy. Profil se potom čte pod běžnou RLS.
        DB::statement(<<<'SQL'
            create function public.storefront_company_id(public_slug text) returns uuid
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select id from public.companies where slug = public_slug
            $$
            SQL);
        DB::statement('revoke all on function public.storefront_company_id(text) from public');
        DB::statement('grant execute on function public.storefront_company_id(text) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function public.storefront_company_id(text)');
    }
};
