<?php

use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Telefony uživatelů jsou pod uživatelskou RLS a příjem zprávy běží jen v kontextu firmy (#237).
        // Funkce odpoví jen na „patří toto číslo aktivnímu členovi firmy z kontextu?“ a vrátí jeho ID:
        // firmu si bere z `app.company_id`, takže se na členy jiné firmy zeptat nejde.
        UserTable::lookupFunction('find_member_id_by_phone', <<<'SQL'
            select i.user_id from public.user_identities i
            join public.memberships m on m.user_id = i.user_id
            where i.kind = 'phone' and i.identifier = $1 and i.verified_at is not null
              and m.state = 'active'
              and m.company_id::text = nullif(current_setting('app.company_id', true), '')
            limit 1
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.find_member_id_by_phone(text)');
    }
};
