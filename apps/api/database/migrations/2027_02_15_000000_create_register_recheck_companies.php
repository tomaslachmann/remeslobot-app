<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Firmy, které se mají znovu dohledat v registru (#209): údaje řekl řemeslník sám i s IČO a subjekt z registru firma
 * nikdy nepřevzala (nemá právní formu). Plánovač je hledá napříč firmami, proto úzká funkce `security definer`,
 * která vrací jen ID firem; zbytek čte příkaz v kontextu firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create function register_recheck_companies(confirmed_after timestamptz, after_id uuid, max_rows integer)
            returns table (company_id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select c.id
                from public.companies c
                where c.details_source = 'manual'
                    and c.ico is not null
                    and c.legal_form is null
                    and c.legal_form_name is null
                    and c.details_confirmed_at >= confirmed_after
                    and (after_id is null or c.id > after_id)
                order by c.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function register_recheck_companies(timestamptz, uuid, integer) from public');
        DB::statement('grant execute on function register_recheck_companies(timestamptz, uuid, integer) to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('drop function register_recheck_companies(timestamptz, uuid, integer)');
    }
};
